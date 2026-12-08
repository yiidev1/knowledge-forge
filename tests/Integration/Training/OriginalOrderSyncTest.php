<?php

declare(strict_types=1);

namespace App\Tests\Integration\Training;

use App\Order58\Application\Items\OrderItemMapper;
use App\Order58\Application\Orders\OrderMapper;
use App\Shared\Application\Time\AppTimeZone;
use App\Shared\Web\Actor\CurrentActor;
use App\Tests\Support\Fake\Ai\RecordingSleeper;
use App\Tests\Support\Fake\Training\ScriptedOriginalOrderClient;
use App\Tests\Support\IntegrationDb;
use App\Tests\Support\MutableClock;
use App\Training\Application\OriginalOrderSyncRunner;
use App\Training\Application\OriginalOrderSyncService;
use App\Training\Application\SyncSettings;
use App\Training\Client\OriginalOrderApiFailed;
use App\Training\Client\OriginalOrderClientInterface;
use App\Training\Domain\SyncDateRange;
use App\Training\Domain\SyncJob;
use App\Training\Domain\SyncJobStatus;
use App\Training\Infrastructure\DbOriginalOrderRepository;
use App\Training\Infrastructure\DbSyncJobRepository;
use App\Training\Infrastructure\DbTrainingStoreReader;
use Closure;
use Codeception\Test\Unit;
use DateTimeImmutable;
use Psr\Log\NullLogger;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

use function array_map;
use function array_sum;
use function gmdate;
use function json_encode;
use function range;
use function str_ends_with;
use function str_repeat;

use const JSON_THROW_ON_ERROR;

/**
 * The Original Order synchronisation, end to end against MySQL, with Order58 scripted.
 *
 * Runs only against a database whose name ends in `_test` (run with `DB_NAME=knowledge_forge_test`):
 * it writes rows, and the development database is not a place to write test rows. Fixture stores sit in
 * the `9876559xx` range and are removed again.
 */
final class OriginalOrderSyncTest extends Unit
{
    private const STORE_A = 987655961;
    private const STORE_B = 987655962;
    private const ORDER_1 = 9876559610001;
    private const ORDER_2 = 9876559610002;
    private const ORDER_FOREIGN = 9876559620009;

    private ConnectionInterface $connection;
    private MutableClock $clock;
    private ScriptedOriginalOrderClient $client;
    private RecordingSleeper $sleeper;
    private DbSyncJobRepository $jobs;
    private DbOriginalOrderRepository $orders;

    protected function _before(): void
    {
        $this->connection = IntegrationDb::connectOrSkip();
        $schema = (string) $this->connection->createCommand('SELECT DATABASE()')->queryScalar();

        if (!str_ends_with($schema, '_test')) {
            self::markTestSkipped('AI Order Training integration tests write rows; run them with DB_NAME set to a *_test database.');
        }

        $this->cleanup();
        $this->seedStore(self::STORE_A, 'Training Sync Fixture A');
        $this->seedStore(self::STORE_B, 'Training Sync Fixture B');

        $this->clock = new MutableClock('2026-12-04 15:00:00');
        $this->client = new ScriptedOriginalOrderClient();
        $this->sleeper = new RecordingSleeper();
        $this->jobs = new DbSyncJobRepository($this->connection);
        $this->orders = new DbOriginalOrderRepository($this->connection);
    }

    protected function _after(): void
    {
        if (isset($this->connection)) {
            $this->cleanup();
        }
    }

    // ------------------------------------------------------------------ one run, start to finish

    public function testAFullSyncImportsOrdersAndItemsAndCompletesInOneRun(): void
    {
        $this->client->scriptList(self::STORE_A, [
            $this->order(self::ORDER_1),
            $this->order(self::ORDER_2, type: 'delivery'),
            // Answered for another store: never imported under this one.
            $this->order(self::ORDER_FOREIGN, account: self::STORE_B),
        ]);
        $this->client->scriptItems(self::ORDER_1, [$this->item(1, self::ORDER_1), $this->item(2, self::ORDER_1)]);
        $this->client->scriptItems(self::ORDER_2, []);

        $job = $this->sync();

        self::assertSame(SyncJobStatus::Completed, $job->status);
        self::assertSame('DONE', $job->stage);
        self::assertSame(3, $job->ordersReceived);
        self::assertSame(2, $job->ordersInserted);
        self::assertSame(1, $job->ordersSkipped);
        self::assertSame(2, $job->itemsSynced);
        self::assertSame(0, $job->itemsFailed);
        self::assertSame(0, $job->itemsPending());
        self::assertSame([[self::STORE_A, '2026-12-01', '2026-12-03']], $this->client->listCalls);
        // Both orders' items in ONE parallel round, at the configured concurrency, with no pause.
        self::assertSame([[self::ORDER_1, self::ORDER_2]], $this->client->rounds);
        self::assertSame([8], $this->client->concurrency);
        self::assertSame([], $this->sleeper->sleeps);

        self::assertSame('SYNCED', $this->column(self::ORDER_1, 'items_status'));
        self::assertSame('EMPTY', $this->column(self::ORDER_2, 'items_status'));
        self::assertSame(2, (int) $this->column(self::ORDER_1, 'items_count'));
        self::assertSame(2, $this->itemCount(self::ORDER_1));
        self::assertSame(0, $this->itemCount(self::ORDER_2));
        self::assertSame('5551234567', $this->column(self::ORDER_1, 'reservation_phone'));
        self::assertSame('take-out', $this->column(self::ORDER_1, 'type'));
        self::assertFalse($this->exists(self::STORE_B, self::ORDER_FOREIGN));

        // Original Orders never land in the Case Order table every other page reads.
        self::assertSame(0, (int) (new Query($this->connection))->from('order58_orders')->where(['account_id' => self::STORE_A])->count());

        // What happened to each order is on record.
        self::assertSame(2, (int) (new Query($this->connection))->from('ai_training_sync_job_orders')->where(['job_id' => $job->id])->count());
    }

    public function testNoPaymentSecretIsStored(): void
    {
        $this->client->scriptList(self::STORE_A, [$this->order(self::ORDER_1)]);
        $this->client->scriptItems(self::ORDER_1, [$this->item(1, self::ORDER_1, withCvv: true)]);

        $this->sync();

        $payload = (string) $this->column(self::ORDER_1, 'payload_json');
        $items = json_encode((new Query($this->connection))->from('ai_training_original_order_items')
            ->where(['store_account_id' => self::STORE_A])->all(), JSON_THROW_ON_ERROR);

        foreach (['cvv', 'card_num', 'exp_date', 'tokFAKEFAKEFAKE', '1 Test Street'] as $secret) {
            self::assertStringNotContainsString($secret, $payload, $secret . ' reached the stored order');
            self::assertStringNotContainsString($secret, $items, $secret . ' reached the stored items');
        }
    }

    /** Orders and their items are stored together, a chunk at a time, in a fixed number of statements. */
    public function testALargeWeekIsFetchedAndSavedInChunks(): void
    {
        $ids = range(self::ORDER_1, self::ORDER_1 + 229);
        $this->client->scriptList(self::STORE_A, array_map(fn(int $id): array => $this->order($id), $ids));

        foreach ($ids as $id) {
            $this->client->scriptItems($id, [$this->item(1, $id), $this->item(2, $id)]);
        }

        $job = $this->sync();

        self::assertSame(SyncJobStatus::Completed, $job->status);
        self::assertSame(230, $job->ordersInserted);
        self::assertSame(230, $job->itemsSynced);
        self::assertSame([100, 100, 30], array_map('count', $this->client->rounds));
        self::assertSame(230, (int) (new Query($this->connection))->from('ai_training_original_orders')
            ->where(['account_id' => self::STORE_A, 'items_status' => 'SYNCED'])->count());
        self::assertSame(460, (int) (new Query($this->connection))->from('ai_training_original_order_items')
            ->where(['store_account_id' => self::STORE_A])->count());
    }

    /** The dialog reads progress from the job row while the run is still going. */
    public function testProgressIsOnTheJobRowWhileItRuns(): void
    {
        $this->client->scriptList(self::STORE_A, [$this->order(self::ORDER_1), $this->order(self::ORDER_2)]);
        $this->client->scriptItems(self::ORDER_1, []);
        $this->client->scriptItems(self::ORDER_2, []);
        $seen = [];
        $jobs = $this->jobs;
        $jobId = $this->newJob();

        $spy = new class ($this->client, static function () use ($jobs, $jobId, &$seen): void {
            $seen[] = $jobs->find($jobId);
        }) implements OriginalOrderClientInterface {
            public function __construct(private OriginalOrderClientInterface $inner, private Closure $peek) {}

            public function listOrders(int $accountId, string $dateFrom, string $dateTo): array
            {
                return $this->inner->listOrders($accountId, $dateFrom, $dateTo);
            }

            public function listItemsFor(int $accountId, array $sourceOrderIds, int $concurrency, ?Closure $onAnswer = null): array
            {
                ($this->peek)();

                return $this->inner->listItemsFor($accountId, $sourceOrderIds, $concurrency, $onAnswer);
            }
        };

        $this->runner(client: $spy)->run($jobId);

        $during = $seen[0] ?? null;
        self::assertInstanceOf(SyncJob::class, $during);
        self::assertSame(SyncJobStatus::Running, $during->status);
        self::assertSame('ITEMS', $during->stage);
        self::assertSame(2, $during->ordersReceived);
        self::assertSame(2, $during->itemsPending());
    }

    // ------------------------------------------------------------------ not asking twice

    public function testASecondSyncOfAnUnchangedRangeAsksForNoItems(): void
    {
        $this->client->scriptList(self::STORE_A, [$this->order(self::ORDER_1), $this->order(self::ORDER_2)]);
        $this->client->scriptItems(self::ORDER_1, [$this->item(1, self::ORDER_1)]);
        $this->client->scriptItems(self::ORDER_2, [$this->item(2, self::ORDER_2)]);
        $this->sync();
        $this->client->itemCalls = [];

        $this->clock->advance('+1 hour');
        $job = $this->sync();

        self::assertSame(SyncJobStatus::Completed, $job->status);
        self::assertSame(2, $job->ordersUnchanged);
        self::assertSame(0, $job->ordersInserted + $job->ordersUpdated);
        self::assertSame(2, $job->itemsSkipped);
        self::assertSame([], $this->client->itemCalls);
    }

    public function testAChangedOrderIsUpdatedAndItsItemsReplaced(): void
    {
        $this->client->scriptList(
            self::STORE_A,
            [$this->order(self::ORDER_1)],
            [$this->order(self::ORDER_1, status: 'refunded', updatedAt: 1796200000)],
        );
        $this->client->scriptItems(
            self::ORDER_1,
            [$this->item(1, self::ORDER_1), $this->item(2, self::ORDER_1)],
            [$this->item(3, self::ORDER_1)],
        );
        $this->sync();

        $this->clock->advance('+1 hour');
        $job = $this->sync();

        self::assertSame(1, $job->ordersUpdated);
        self::assertSame(1, $job->itemsSynced);
        self::assertSame('refunded', $this->column(self::ORDER_1, 'status'));
        self::assertSame(1, $this->itemCount(self::ORDER_1));
        self::assertSame(
            [3],
            array_map('intval', (new Query($this->connection))->select('source_item_id')->from('ai_training_original_order_items')
                ->where(['store_account_id' => self::STORE_A, 'source_order_id' => self::ORDER_1])->column()),
        );
        // Updated in place: the identity key holds, no second row.
        self::assertSame(1, (int) (new Query($this->connection))->from('ai_training_original_orders')
            ->where(['account_id' => self::STORE_A, 'source_order_id' => self::ORDER_1])->count());
    }

    // ------------------------------------------------------------------ failures

    public function testATemporaryFailureIsAskedAgainAfterAShortPause(): void
    {
        $this->client->scriptList(self::STORE_A, [$this->order(self::ORDER_1)]);
        $this->client->scriptItems(self::ORDER_1, OriginalOrderApiFailed::fromStatus(503, null), [$this->item(1, self::ORDER_1)]);

        $job = $this->sync();

        self::assertSame(SyncJobStatus::Completed, $job->status);
        self::assertSame([1.0], $this->sleeper->sleeps);
        self::assertSame(1, $this->itemCount(self::ORDER_1));
    }

    /** Listed so the trainer knows it exists — but never Ready, because it has no items. */
    public function testANewOrderWhoseItemsKeepFailingIsStoredAsFailed(): void
    {
        $this->client->scriptList(self::STORE_A, [$this->order(self::ORDER_1), $this->order(self::ORDER_2)]);
        $this->client->scriptItems(self::ORDER_1, OriginalOrderApiFailed::fromStatus(503, null));
        $this->client->scriptItems(self::ORDER_2, []);

        $job = $this->sync();

        self::assertSame(SyncJobStatus::Partial, $job->status);
        self::assertSame(1, $job->itemsFailed);
        self::assertSame(1, $job->itemsSynced);
        self::assertSame([1.0, 2.0], $this->sleeper->sleeps, 'three attempts, a short pause between each');
        self::assertSame('FAILED', $this->column(self::ORDER_1, 'items_status'));
        self::assertNotNull($this->column(self::ORDER_1, 'items_error'));
        self::assertSame(0, $this->itemCount(self::ORDER_1));
        self::assertSame('EMPTY', $this->column(self::ORDER_2, 'items_status'));
        self::assertStringContainsString('Sync again', (string) $job->errorSummary);
        self::assertSame(self::ORDER_1, $job->failedOrders[0]['order'] ?? null);
    }

    /** A changed order whose new items cannot be fetched keeps its previous, consistent version. */
    public function testAChangedOrderWhoseItemsFailKeepsItsPreviousVersion(): void
    {
        $this->client->scriptList(
            self::STORE_A,
            [$this->order(self::ORDER_1)],
            [$this->order(self::ORDER_1, status: 'refunded', updatedAt: 1796200000)],
        );
        $this->client->scriptItems(
            self::ORDER_1,
            [$this->item(1, self::ORDER_1), $this->item(2, self::ORDER_1)],
            OriginalOrderApiFailed::fromStatus(503, null),
        );
        $this->sync();

        $this->clock->advance('+1 hour');
        $job = $this->sync();

        self::assertSame(SyncJobStatus::Partial, $job->status);
        self::assertSame(0, $job->ordersUpdated);
        self::assertSame('completed', $this->column(self::ORDER_1, 'status'), 'the order is not half-updated');
        self::assertSame('SYNCED', $this->column(self::ORDER_1, 'items_status'));
        self::assertSame(2, $this->itemCount(self::ORDER_1));
        self::assertNotNull($this->column(self::ORDER_1, 'items_error'));
    }

    public function testARateLimitWaitsForRetryAfterWithoutSpendingAnAttempt(): void
    {
        $limited = OriginalOrderApiFailed::fromStatus(429, 7);
        $this->client->scriptList(self::STORE_A, [$this->order(self::ORDER_1)]);
        // More 429s than there are attempts: a rate limit is not a failure of the order.
        $this->client->scriptItems(self::ORDER_1, $limited, $limited, $limited, [$this->item(1, self::ORDER_1)]);

        $job = $this->sync();

        self::assertSame(SyncJobStatus::Completed, $job->status);
        self::assertSame([7.0, 7.0, 7.0], $this->sleeper->sleeps);
    }

    public function testRateLimitWaitingIsBounded(): void
    {
        $this->client->scriptList(self::STORE_A, [$this->order(self::ORDER_1)]);
        $this->client->scriptItems(self::ORDER_1, OriginalOrderApiFailed::fromStatus(429, 3600));

        $job = $this->sync();

        self::assertSame(SyncJobStatus::Partial, $job->status);
        self::assertSame(
            (float) SyncSettings::MAX_TOTAL_RATE_LIMIT_WAIT_SECONDS,
            array_sum($this->sleeper->sleeps),
            'each wait is capped, and so is their total',
        );
        self::assertSame('FAILED', $this->column(self::ORDER_1, 'items_status'));
    }

    public function testARefusedCredentialStopsTheSyncAndSavesNothingHalfWay(): void
    {
        $this->client->scriptList(self::STORE_A, [$this->order(self::ORDER_1), $this->order(self::ORDER_2)]);
        $this->client->scriptItems(self::ORDER_1, OriginalOrderApiFailed::fromStatus(401, null));
        $this->client->scriptItems(self::ORDER_2, []);

        $job = $this->sync();

        self::assertSame(SyncJobStatus::Failed, $job->status);
        self::assertStringContainsString('refused the credential', (string) $job->errorSummary);
        self::assertCount(1, $this->client->rounds, 'nothing is asked after the credential was refused');
        self::assertFalse($this->exists(self::STORE_A, self::ORDER_1));
        self::assertFalse($this->exists(self::STORE_A, self::ORDER_2));
    }

    public function testATransientListFailureIsRetriedThenGivesUp(): void
    {
        $this->client->scriptList(self::STORE_A, OriginalOrderApiFailed::unreachable());

        $job = $this->sync();

        self::assertSame(SyncJobStatus::Failed, $job->status);
        self::assertCount(3, $this->client->listCalls);
        self::assertSame([1.0, 2.0], $this->sleeper->sleeps);
        self::assertStringContainsString('could not be reached', (string) $job->errorSummary);
    }

    public function testARefusedListFailsAtOnce(): void
    {
        $this->client->scriptList(self::STORE_A, OriginalOrderApiFailed::fromStatus(400, null));

        $job = $this->sync();

        self::assertSame(SyncJobStatus::Failed, $job->status);
        self::assertCount(1, $this->client->listCalls);
        self::assertSame([], $this->sleeper->sleeps);
    }

    public function testAnItemNamingAnotherOrderFailsThatOrderAlone(): void
    {
        $this->client->scriptList(self::STORE_A, [$this->order(self::ORDER_1), $this->order(self::ORDER_2)]);
        $this->client->scriptItems(self::ORDER_1, [$this->item(1, self::ORDER_2)]);
        $this->client->scriptItems(self::ORDER_2, [$this->item(2, self::ORDER_2)]);

        $job = $this->sync();

        self::assertSame(SyncJobStatus::Partial, $job->status);
        self::assertSame(1, $job->itemsFailed);
        self::assertSame(1, $job->itemsSynced);
        self::assertSame('FAILED', $this->column(self::ORDER_1, 'items_status'));
        self::assertSame(0, $this->itemCount(self::ORDER_1));
        self::assertSame(1, $this->itemCount(self::ORDER_2));
    }

    // ------------------------------------------------------------------ duplicates and interruptions

    public function testOneRunningSyncPerStore(): void
    {
        [$first, $joinedFirst] = $this->jobs->createOrJoin(self::STORE_A, $this->range(), 'ADMIN', 1, $this->clock->now());
        [$again, $joinedAgain] = $this->jobs->createOrJoin(self::STORE_A, $this->range('2026-11-30'), 'OPERATION', 7, $this->clock->now());
        [$other, $joinedOther] = $this->jobs->createOrJoin(self::STORE_B, $this->range(), 'ADMIN', 1, $this->clock->now());

        self::assertFalse($joinedFirst);
        self::assertTrue($joinedAgain);
        self::assertSame($first, $again);
        self::assertFalse($joinedOther);
        self::assertNotSame($first, $other);

        // Once finished, the store can be synchronised again.
        $this->client->scriptList(self::STORE_A, []);
        $this->runner()->run($first);
        [$next, $joinedNext] = $this->jobs->createOrJoin(self::STORE_A, $this->range(), 'ADMIN', 1, $this->clock->now());
        self::assertFalse($joinedNext);
        self::assertNotSame($first, $next);
    }

    /** A run is taken once: a second press, a second tab or a replayed request changes nothing. */
    public function testASyncRunsOnlyOnce(): void
    {
        $this->client->scriptList(self::STORE_A, [$this->order(self::ORDER_1)]);
        $this->client->scriptItems(self::ORDER_1, []);
        $jobId = $this->newJob();

        $this->runner()->run($jobId);
        $again = $this->runner()->run($jobId);

        self::assertSame(SyncJobStatus::Completed, $again?->status);
        self::assertCount(1, $this->client->listCalls);
    }

    /** A request that died mid-sync never blocks the store: its heartbeat runs out and it is closed. */
    public function testAnInterruptedSyncIsClosedAndDoesNotBlockTheStore(): void
    {
        $jobId = $this->newJob();
        self::assertTrue($this->jobs->claim($jobId, str_repeat('a', 32), $this->clock->now(), $this->clock->now()->modify('+120 seconds')));

        $this->clock->advance('+60 seconds');
        [$joined, $wasJoined] = $this->jobs->createOrJoin(self::STORE_A, $this->range(), 'ADMIN', 1, $this->clock->now());
        self::assertTrue($wasJoined, 'still beating: the press joins it');
        self::assertSame($jobId, $joined);

        $this->clock->advance('+61 seconds');
        [$fresh, $freshJoined] = $this->jobs->createOrJoin(self::STORE_A, $this->range(), 'ADMIN', 1, $this->clock->now());
        self::assertFalse($freshJoined);
        self::assertNotSame($jobId, $fresh);

        $dead = $this->jobs->find($jobId);
        self::assertSame(SyncJobStatus::Failed, $dead?->status);
        self::assertStringContainsString('interrupted', (string) $dead?->errorSummary);
        self::assertSame([$fresh], array_map(static fn(SyncJob $j): int => $j->id, $this->jobsFor(self::STORE_A)));
    }

    // ------------------------------------------------------------------ the request

    public function testOnlyStaffMayRequestASyncAndTheRangeIsCheckedOnTheServer(): void
    {
        $agent = new CurrentActor();
        $agent->setAgent(41, 'Agent');
        $refused = $this->service($agent)->request((string) self::STORE_A, '2026-12-01', '2026-12-02');
        self::assertFalse($refused->isAccepted());
        self::assertArrayHasKey('form', $refused->errors);

        $operation = new CurrentActor();
        $operation->setOperation(42, 'Operation');
        $service = $this->service($operation);

        self::assertArrayHasKey('dates', $service->request((string) self::STORE_A, '2026-11-26', '2026-12-03')->errors);
        self::assertArrayHasKey('dates', $service->request((string) self::STORE_A, '2026-12-04', '2026-12-05')->errors);
        self::assertArrayHasKey('store', $service->request('987655999', '2026-12-01', '2026-12-02')->errors);
        self::assertArrayHasKey('store', $service->request('1 OR 1=1', '2026-12-01', '2026-12-02')->errors);

        // Order58 answers at most 6 inclusive dates (7 are refused with HTTP 400 since 2026-12-08).
        self::assertArrayHasKey('dates', $service->request((string) self::STORE_A, '2026-11-28', '2026-12-04')->errors);
        $accepted = $service->request((string) self::STORE_A, '2026-11-29', '2026-12-04');
        self::assertTrue($accepted->isAccepted());
        self::assertFalse($accepted->joined);
        self::assertSame('2026-11-29', $accepted->job?->dateFrom);
        self::assertSame('OPERATION', (new Query($this->connection))->select('requested_by_type')->from('ai_training_sync_jobs')
            ->where(['id' => $accepted->job?->id])->scalar());

        // Pressing again joins the sync already running rather than starting a second.
        $again = $service->request((string) self::STORE_A, '2026-12-01', '2026-12-01');
        self::assertTrue($again->joined);
        self::assertSame($accepted->job?->id, $again->job?->id);
    }

    // ------------------------------------------------------------------ harness

    private function runner(?SyncSettings $settings = null, ?OriginalOrderClientInterface $client = null): OriginalOrderSyncRunner
    {
        return new OriginalOrderSyncRunner(
            $this->jobs,
            $this->orders,
            $client ?? $this->client,
            new OrderMapper(),
            new OrderItemMapper(),
            $this->clock,
            $this->sleeper,
            new NullLogger(),
            $settings ?? new SyncSettings(),
        );
    }

    private function service(CurrentActor $actor): OriginalOrderSyncService
    {
        return new OriginalOrderSyncService(
            new DbTrainingStoreReader($this->connection),
            $this->jobs,
            $actor,
            $this->clock,
            new AppTimeZone('America/New_York'),
        );
    }

    /** Starts a sync and runs it, the way Sync Orders does. */
    private function sync(): SyncJob
    {
        $this->sleeper->sleeps = [];
        $job = $this->runner()->run($this->newJob());
        self::assertNotNull($job);

        return $job;
    }

    private function newJob(int $store = self::STORE_A): int
    {
        [$id] = $this->jobs->createOrJoin($store, $this->range(), 'ADMIN', 1, $this->clock->now());

        return $id;
    }

    /** @return list<SyncJob> the running syncs of one store */
    private function jobsFor(int $store): array
    {
        $jobs = [];

        foreach ($this->jobs->active($this->clock->now()) as $job) {
            if ($job->accountId === $store) {
                $jobs[] = $job;
            }
        }

        return $jobs;
    }

    private function range(string $from = '2026-12-01', string $to = '2026-12-03'): SyncDateRange
    {
        [$range] = SyncDateRange::create($from, $to, 7, new DateTimeImmutable('2026-12-04'));
        self::assertNotNull($range);

        return $range;
    }

    /** @return array<string, mixed> */
    private function order(
        int $id,
        int $account = self::STORE_A,
        string $type = 'take-out',
        string $status = 'completed',
        int $updatedAt = 1796120100,
    ): array {
        return [
            'id' => (string) $id,
            'account_id' => (string) $account,
            'uid' => 'u' . $id,
            'seq' => '17',
            'type' => $type,
            'status' => $status,
            'created_at' => '1796120000',
            'updated_at' => (string) $updatedAt,
            'timezone' => 'America/New_York',
            'total' => '21.50',
            'data' => json_encode([
                'reservation' => ['phone' => '5551234567'],
                'cvv' => '999',
                'card_num' => 'tokFAKEFAKEFAKE|4242',
                'exp_date' => '01/2030',
                'billing_zip' => '10001',
                'street1' => '1 Test Street',
            ], JSON_THROW_ON_ERROR),
        ];
    }

    /** @return array<string, mixed> */
    private function item(int $id, int $orderId, bool $withCvv = false): array
    {
        $data = ['product' => ['id' => 7, 'name' => 'Margherita'], 'additionals' => [], 'combinations' => []];

        if ($withCvv) {
            $data['cvv'] = '999';
        }

        return [
            'id' => (string) $id,
            'order_id' => (string) $orderId,
            'account_id' => '4242424',
            'name' => 'Margherita',
            'qty' => '1',
            'price' => '12.50',
            'data' => json_encode($data, JSON_THROW_ON_ERROR),
        ];
    }

    private function column(int $orderId, string $column): mixed
    {
        $value = (new Query($this->connection))->select($column)->from('ai_training_original_orders')
            ->where(['account_id' => self::STORE_A, 'source_order_id' => $orderId])->scalar();

        return $value === false ? null : $value;
    }

    private function itemCount(int $orderId): int
    {
        return (int) (new Query($this->connection))->from('ai_training_original_order_items')
            ->where(['store_account_id' => self::STORE_A, 'source_order_id' => $orderId])->count();
    }

    private function exists(int $store, int $orderId): bool
    {
        return (new Query($this->connection))->from('ai_training_original_orders')
            ->where(['account_id' => $store, 'source_order_id' => $orderId])->exists();
    }

    private function seedStore(int $sourceId, string $name): void
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->connection->createCommand()->insert('{{%order58_stores}}', [
            'source_id' => $sourceId,
            'name' => $name,
            'active' => 1,
            'sync_hash' => str_repeat('0', 64),
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    /** Scoped to this test's own stores; never a blanket delete. */
    private function cleanup(): void
    {
        foreach ([self::STORE_A, self::STORE_B] as $store) {
            // Items and job orders go with their parents (ON DELETE CASCADE).
            $this->connection->createCommand()->delete('{{%ai_training_sync_jobs}}', ['account_id' => $store])->execute();
            $this->connection->createCommand()->delete('{{%ai_training_original_orders}}', ['account_id' => $store])->execute();
            $this->connection->createCommand()->delete('{{%order58_stores}}', ['source_id' => $store])->execute();
        }
    }
}
