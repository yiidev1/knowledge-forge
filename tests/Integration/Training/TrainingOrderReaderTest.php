<?php

declare(strict_types=1);

namespace App\Tests\Integration\Training;

use App\Shared\Order58\DemoLinkStatus;
use App\Tests\Support\IntegrationDb;
use App\Training\Application\PracticeReadiness;
use App\Training\Domain\OrderAttemptsFilter;
use App\Training\Domain\OrderSource;
use App\Training\Domain\TrainingOrder;
use App\Training\Domain\TrainingOrderQuery;
use App\Training\Domain\TrainingProgress;
use App\Training\Domain\TrainingProgressFilter;
use App\Training\Infrastructure\DbTrainingAttemptRepository;
use App\Training\Infrastructure\DbTrainingOrderReader;
use App\Training\Infrastructure\DbTrainingStoreReader;
use Codeception\Test\Unit;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

use function array_filter;
use function array_map;
use function array_sum;
use function array_unique;
use function array_values;
use function bin2hex;
use function count;
use function gmdate;
use function hash;
use function random_bytes;
use function str_ends_with;
use function str_repeat;

/**
 * The AI Order Training listing against MySQL: the three sources, the union's de-duplication, every
 * filter, deterministic paging, and the agent's store scope.
 *
 * Fixture stores sit in the `9876559xx` range; rows are removed again. Runs only against a `*_test`
 * database.
 */
final class TrainingOrderReaderTest extends Unit
{
    private const STORE_A = 987655971;
    private const STORE_B = 987655972;

    /**
     * Noon on 2100-01-01 in New York. Every fixture falls on that one day and every query is limited to
     * it, so rows other tests leave on the database cannot reach these assertions.
     */
    private const T0 = 4102506000;
    private const DAY = '2100-01-01';

    private ConnectionInterface $connection;
    private DbTrainingOrderReader $reader;

    protected function _before(): void
    {
        $this->connection = IntegrationDb::connectOrSkip();
        $schema = (string) $this->connection->createCommand('SELECT DATABASE()')->queryScalar();

        if (!str_ends_with($schema, '_test')) {
            self::markTestSkipped('AI Order Training integration tests write rows; run them with DB_NAME set to a *_test database.');
        }

        $this->cleanup();
        $this->reader = new DbTrainingOrderReader($this->connection);

        $this->seedStore(self::STORE_A, 'Reader Fixture A', 'reader-a.order58.com');
        $this->seedStore(self::STORE_B, 'Reader Fixture B', null);

        // Original Orders. Order 1001 exists in BOTH stores: identity is (store, order), never the order alone.
        $this->seedOriginal(self::STORE_A, 1001, 'take-out', self::T0 + 400, '5551230001');
        $this->seedOriginal(self::STORE_A, 1002, 'delivery', self::T0 + 300, '5551230002');
        $this->seedOriginal(self::STORE_B, 1001, 'take-out', self::T0 + 500, '5551230003');

        // Case Orders: 1002 is also an Original Order (shown once under All), 1003 is Case-only.
        $this->seedCase(self::STORE_A, 1002, 'delivery', self::T0 + 300, '5551230002');
        $this->seedCase(self::STORE_A, 1003, 'take-out', self::T0 + 100, null);

        // Store A has practice material, so an agent may see it; store B has none.
        $this->seedRecording(self::STORE_A, 1003);
    }

    protected function _after(): void
    {
        if (isset($this->connection)) {
            $this->cleanup();
        }
    }

    public function testOriginalIsTheDefaultSourceNewestFirst(): void
    {
        $rows = $this->page([]);

        self::assertSame(['B-1001', 'A-1001', 'A-1002'], self::keys($rows));
        self::assertSame(3, $this->reader->count($this->query([]), false));
        self::assertSame(OrderSource::Original, $rows[0]->source);
        self::assertSame('Reader Fixture B', $rows[0]->storeName);
    }

    public function testCaseOrdersComeFromTheExistingCaseOrderTable(): void
    {
        $rows = $this->page(['source' => 'case']);

        self::assertSame(['A-1002', 'A-1003'], self::keys($rows));
        self::assertSame(OrderSource::Case, $rows[0]->source);
        self::assertTrue($rows[0]->inOriginal, 'A-1002 is also an Original Order');
        self::assertFalse($rows[1]->inOriginal);
    }

    /** An order present in both sources is listed once, as the Original Order, marked as in both. */
    public function testAllListsEachOrderOnce(): void
    {
        $rows = $this->page(['source' => 'all']);

        self::assertSame(['B-1001', 'A-1001', 'A-1002', 'A-1003'], self::keys($rows));
        self::assertSame(4, $this->reader->count($this->query(['source' => 'all']), false));

        $both = $rows[2];
        self::assertSame(OrderSource::Original, $both->source);
        self::assertTrue($both->inOriginal);
        self::assertTrue($both->inCase);
        self::assertSame(OrderSource::Case, $rows[3]->source);
    }

    /** Pages of the union never repeat or skip an order, at every page size. */
    /**
     * Pages of the union never repeat or skip an order.
     *
     * Enough rows for three pages of 25, interleaved between the two sources, with Case Orders that
     * duplicate Original ones and two stores sharing a timestamp — the cases where a union page boundary
     * could drift.
     */
    public function testPagingIsDeterministicAcrossTheUnion(): void
    {
        for ($i = 0; $i < 30; ++$i) {
            $at = self::T0 - 1000 + $i * 10;
            $this->seedOriginal(self::STORE_A, 2000 + $i, 'take-out', $at, null);
            $this->seedCase(self::STORE_A, 3000 + $i, 'take-out', $at + 5, null);

            if ($i % 2 === 0) {
                // The same order in both sources: listed once.
                $this->seedCase(self::STORE_A, 2000 + $i, 'take-out', $at, null);
            }
        }

        // A tie on the timestamp AND the order number, broken by the store.
        $this->seedOriginal(self::STORE_B, 2000, 'take-out', self::T0 - 1000, null);

        $total = $this->reader->count($this->query(['source' => 'all']), false);
        self::assertSame(4 + 30 + 30 + 1, $total);

        $seen = [];
        $previous = null;

        for ($page = 1; $page <= 3; ++$page) {
            foreach ($this->reader->page($this->query(['source' => 'all', 'page' => (string) $page]), false) as $order) {
                $seen[] = $order->accountId . '-' . $order->sourceOrderId;
                $key = [$order->createdAt, $order->sourceOrderId, $order->accountId];

                if ($previous !== null) {
                    self::assertLessThan(0, $key <=> $previous, 'rows are strictly newest first');
                }

                $previous = $key;
            }
        }

        self::assertCount($total, $seen);
        self::assertSame($seen, array_values(array_unique($seen)));
        self::assertSame([], $this->reader->page($this->query(['source' => 'all', 'page' => '4']), false));
    }

    public function testFilters(): void
    {
        self::assertSame(['A-1001', 'A-1002'], self::keys($this->page(['store' => (string) self::STORE_A])));
        self::assertSame(['B-1001', 'A-1001', 'A-1003'], self::keys($this->page(['source' => 'all', 'type' => 'pickup'])));
        self::assertSame(['A-1002'], self::keys($this->page(['source' => 'all', 'type' => 'delivery'])));
        self::assertSame(['B-1001', 'A-1001'], self::keys($this->page(['order' => '1001'])));
        self::assertSame(0, $this->reader->count($this->query(['type' => 'dine-in']), false));
    }

    public function testTheDateFilterIsWholeDaysInTheApplicationTimezone(): void
    {
        self::assertSame(4, $this->reader->count($this->query(['source' => 'all']), false));
        self::assertSame(0, $this->reader->count($this->query(['source' => 'all', 'date_from' => '2099-12-31', 'date_to' => '2099-12-31']), false));
        self::assertSame(0, $this->reader->count($this->query(['source' => 'all', 'date_from' => '2100-01-02', 'date_to' => '2100-01-02']), false));
    }

    public function testAnAgentSeesOnlyStoresWithPracticeMaterial(): void
    {
        $rows = $this->reader->page($this->query(['source' => 'all']), true);

        self::assertSame(['A-1001', 'A-1002', 'A-1003'], self::keys($rows));
        self::assertSame(3, $this->reader->count($this->query(['source' => 'all']), true));

        $stores = array_map(static fn($s): int => $s->accountId, (new DbTrainingStoreReader($this->connection))->all(true));
        self::assertContains(self::STORE_A, $stores);
        self::assertNotContains(self::STORE_B, $stores);
    }

    public function testFindIsScopedByStoreSourceAndAgent(): void
    {
        $a = $this->reader->find(OrderSource::Original, self::STORE_A, 1001, false);
        $b = $this->reader->find(OrderSource::Original, self::STORE_B, 1001, false);

        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertSame('5551230001', $a->phone);
        self::assertSame('5551230003', $b->phone);
        self::assertNull($this->reader->find(OrderSource::Case, self::STORE_A, 1001, false));
        self::assertNull($this->reader->find(OrderSource::All, self::STORE_A, 1001, false));
        self::assertNull($this->reader->find(OrderSource::Original, self::STORE_B, 1001, true), 'an agent cannot open a store outside their scope');
        self::assertNotNull($this->reader->find(OrderSource::Original, self::STORE_A, 1001, true));
    }

    /** Readiness is the existing Demo URL rule — a trusted host and a phone — or the reason why not. */
    public function testPracticeReadinessUsesTheExistingLinkRules(): void
    {
        $ready = PracticeReadiness::of($this->found(OrderSource::Original, self::STORE_A, 1001));
        self::assertTrue($ready->isReady());
        self::assertSame('https://reader-a.order58.com/admin/demo/order/make/1001-5551230001', $ready->url);

        self::assertSame(
            DemoLinkStatus::HostUnavailable->message(),
            PracticeReadiness::of($this->found(OrderSource::Original, self::STORE_B, 1001))->reason,
        );
        self::assertSame(
            DemoLinkStatus::PhoneUnavailable->message(),
            PracticeReadiness::of($this->found(OrderSource::Case, self::STORE_A, 1003))->reason,
        );
    }

    /** An Original Order is never Ready until its items are stored completely. */
    public function testAnOriginalOrderWithoutCompleteItemsIsNotReady(): void
    {
        $this->seedOriginal(self::STORE_A, 1201, 'take-out', self::T0 + 50, '5551230009', 'PENDING');
        $this->seedOriginal(self::STORE_A, 1202, 'take-out', self::T0 + 60, '5551230009', 'FAILED');
        $this->seedOriginal(self::STORE_A, 1203, 'take-out', self::T0 + 70, '5551230009', 'EMPTY');

        $pending = PracticeReadiness::of($this->found(OrderSource::Original, self::STORE_A, 1201));
        $failed = PracticeReadiness::of($this->found(OrderSource::Original, self::STORE_A, 1202));

        self::assertFalse($pending->isReady());
        self::assertSame('Order details not synchronised yet', $pending->reason);
        self::assertFalse($failed->isReady());
        self::assertStringContainsString('could not be fetched', $failed->reason);
        self::assertTrue(PracticeReadiness::of($this->found(OrderSource::Original, self::STORE_A, 1203))->isReady(), 'no items is a complete answer');
    }

    // ------------------------------------------------------------------ harness

    /**
     * The Trainee Panel's status filter agrees, order by order, with the state the listing shows
     * (`trainingStatesFor()` through {@see TrainingProgress::ofState()}), and the four counts add up to the list.
     */
    public function testTheStatusFilterMatchesTheListingsOwnStates(): void
    {
        $me = 987655962;
        $types = ['AGENT', 'TRAINEE'];
        // A-1001: completed, then opened again without a call — a draft counts for nothing.
        $this->seedAttempt('original', self::STORE_A, 1001, 'AGENT', $me, 'COMPLETED', true);
        $this->seedAttempt('original', self::STORE_A, 1001, 'TRAINEE', $me, 'OPEN', false);
        // A-1002: cancelled after a completed one; as a Case Order it is untouched.
        $this->seedAttempt('original', self::STORE_A, 1002, 'TRAINEE', $me, 'COMPLETED', true);
        $this->seedAttempt('original', self::STORE_A, 1002, 'TRAINEE', $me, 'CANCELLED', true);
        // A-1003 (a Case Order): started, not finished. B-1001: only a cancelled draft, and somebody else's result.
        $this->seedAttempt('case', self::STORE_A, 1003, 'TRAINEE', $me, 'OPEN', true);
        $this->seedAttempt('original', self::STORE_B, 1001, 'TRAINEE', $me, 'CANCELLED', false);
        $this->seedAttempt('original', self::STORE_B, 1001, 'TRAINEE', $me + 1, 'COMPLETED', true);

        $base = $this->query(['source' => 'all']);
        $counts = $this->reader->progressCounts($base, false, $types, $me);
        self::assertSame(['not_started' => 1, 'in_progress' => 1, 'completed' => 1, 'cancelled' => 1], $counts);
        self::assertSame($this->reader->count($base, false), array_sum($counts));

        $listed = $this->reader->page($base, false);
        $states = (new DbTrainingAttemptRepository($this->connection))->trainingStatesFor(
            array_map(static fn(TrainingOrder $o): array => [$o->source->value, $o->accountId, $o->sourceOrderId], $listed),
            $types,
            $me,
        );

        foreach (TrainingProgress::cases() as $progress) {
            $shown = array_values(array_filter($listed, static fn(TrainingOrder $o): bool => TrainingProgress::ofState($states[$o->source->value . '|' . $o->accountId . '|' . $o->sourceOrderId] ?? null) === $progress));
            $query = $base->withProgress(new TrainingProgressFilter($progress, $types, $me));
            self::assertSame(self::keys($shown), self::keys($this->reader->page($query, false)), $progress->value);
            self::assertSame($counts[$progress->value], $this->reader->count($query, false), $progress->value);
        }

        // Combined with the other filters and the practice scope (store B has nothing to practise on).
        $completed = new TrainingProgressFilter(TrainingProgress::Completed, $types, $me);
        self::assertSame(['A-1001'], self::keys($this->reader->page($this->query(['type' => 'pickup', 'store' => (string) self::STORE_A])->withProgress($completed), true)));
        self::assertSame([], self::keys($this->reader->page($this->query(['type' => 'delivery'])->withProgress($completed), true)));
        self::assertSame(['not_started' => 0, 'in_progress' => 0, 'completed' => 1, 'cancelled' => 1], $this->reader->progressCounts($this->query([]), true, $types, $me));
        self::assertSame(['not_started' => 1, 'in_progress' => 1, 'completed' => 0, 'cancelled' => 0], $this->reader->progressCounts($this->query(['source' => 'case']), true, $types, $me));
        // Somebody who never trained: everything is not started.
        self::assertSame(['not_started' => 4, 'in_progress' => 0, 'completed' => 0, 'cancelled' => 0], $this->reader->progressCounts($base, false, ['TRAINEE'], $me + 2));
    }

    /**
     * The administrators' Attempts filter, for everybody's attempts: each order is on the side the Results column puts it
     * on, with and without attempts add up to the list, and it combines with the other filters.
     */
    public function testTheAttemptsFilterMatchesTheResultsColumn(): void
    {
        // A-1001: a result and an unfinished attempt by different people. A-1002: only unfinished. As a Case Order it has a
        // result, which is another order's. A-1003 (Case only): a cancelled call. B-1001: opened, never called.
        $this->seedAttempt('original', self::STORE_A, 1001, 'TRAINEE', 987655962, 'COMPLETED', true);
        $this->seedAttempt('original', self::STORE_A, 1001, 'ADMIN', 987655963, 'AWAITING', true);
        $this->seedAttempt('original', self::STORE_A, 1002, 'AGENT', 987655962, 'OPEN', true);
        $this->seedAttempt('case', self::STORE_A, 1002, 'AGENT', 987655962, 'COMPLETED', true);
        $this->seedAttempt('case', self::STORE_A, 1003, 'TRAINEE', 987655962, 'CANCELLED', true);
        $this->seedAttempt('original', self::STORE_B, 1001, 'TRAINEE', 987655962, 'OPEN', false);
        $repository = new DbTrainingAttemptRepository($this->connection);

        foreach ([[], ['source' => 'case'], ['source' => 'all'], ['type' => 'pickup'], ['store' => (string) self::STORE_A, 'source' => 'all']] as $params) {
            $base = $this->query($params);
            $listed = $this->reader->page($base, false);
            $counts = $repository->countsFor(array_map(static fn(TrainingOrder $o): array => [$o->source->value, $o->accountId, $o->sourceOrderId], $listed));

            foreach (OrderAttemptsFilter::cases() as $filter) {
                $want = array_values(array_filter($listed, static function (TrainingOrder $o) use ($counts, $filter): bool {
                    $n = $counts[$o->source->value . '|' . $o->accountId . '|' . $o->sourceOrderId] ?? ['results' => 0, 'attempts' => 0];

                    return match ($filter) {
                        OrderAttemptsFilter::Attempts => $n['attempts'] > 0,
                        OrderAttemptsFilter::Results => $n['results'] > 0,
                        OrderAttemptsFilter::None => $n['attempts'] === 0,
                    };
                }));
                $query = $base->withAttempts($filter);
                self::assertSame(self::keys($want), self::keys($this->reader->page($query, false)), $filter->value);
                self::assertSame(count($want), $this->reader->count($query, false), $filter->value);
            }
        }

        self::assertSame(['A-1001'], self::keys($this->reader->page($this->query([])->withAttempts(OrderAttemptsFilter::Results), false)));
        self::assertSame(['B-1001'], self::keys($this->reader->page($this->query([])->withAttempts(OrderAttemptsFilter::None), false)));
    }

    private function seedAttempt(string $source, int $store, int $order, string $type, int $actor, string $status, bool $called): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->connection->createCommand()->insert('{{%ai_training_attempts}}', [
            'public_id' => bin2hex(random_bytes(16)), 'source' => $source, 'account_id' => $store, 'source_order_id' => $order,
            'actor_type' => $type, 'actor_id' => $actor, 'actor_name' => 'Reader Fixture', 'status' => $status,
            'call_status' => $called ? 'ENDED' : 'NOT_STARTED', 'call_started_at' => $called ? $now : null,
            'expected_json' => '{}', 'scenario_json' => '{}', 'state_json' => '{}', 'transcript_json' => '[]', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    /**
     * @param array<string, string> $params
     *
     * @return list<TrainingOrder>
     */
    private function page(array $params): array
    {
        return $this->reader->page($this->query($params), false);
    }

    /** @param array<string, string> $params limited to the fixtures' day unless a test names other dates */
    private function query(array $params): TrainingOrderQuery
    {
        return TrainingOrderQuery::fromRequest(
            $params + ['date_from' => self::DAY, 'date_to' => self::DAY],
            new \DateTimeZone('America/New_York'),
        );
    }

    private function found(OrderSource $source, int $store, int $order): TrainingOrder
    {
        $found = $this->reader->find($source, $store, $order, false);
        self::assertNotNull($found);

        return $found;
    }

    /**
     * Fixture rows only, as `A-1001` / `B-1001`; anything else on the database is ignored.
     *
     * @param list<TrainingOrder> $rows
     *
     * @return list<string>
     */
    private static function keys(array $rows): array
    {
        $keys = [];

        foreach ($rows as $row) {
            if ($row->accountId === self::STORE_A || $row->accountId === self::STORE_B) {
                $keys[] = ($row->accountId === self::STORE_A ? 'A' : 'B') . '-' . $row->sourceOrderId;
            }
        }

        return $keys;
    }

    private function seedStore(int $sourceId, string $name, ?string $host): void
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->connection->createCommand()->insert('{{%order58_stores}}', [
            'source_id' => $sourceId,
            'name' => $name,
            'host' => $host,
            'active' => 1,
            'sync_hash' => str_repeat('0', 64),
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    private function seedOriginal(int $store, int $order, string $type, int $createdAt, ?string $phone, string $itemsStatus = 'SYNCED'): void
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->connection->createCommand()->insert('{{%ai_training_original_orders}}', [
            'account_id' => $store,
            'source_order_id' => $order,
            'type' => $type,
            'reservation_phone' => $phone,
            'timezone' => 'America/New_York',
            'source_created_at' => $createdAt,
            'payload_json' => '{}',
            'content_hash' => hash('sha256', $store . '-' . $order),
            'items_status' => $itemsStatus,
            'first_synced_at' => $now,
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    private function seedCase(int $store, int $order, string $type, int $createdAt, ?string $phone): void
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->connection->createCommand()->insert('{{%order58_orders}}', [
            'account_id' => $store,
            'source_order_id' => $order,
            'type' => $type,
            'reservation_phone' => $phone,
            'timezone' => 'America/New_York',
            'source_created_at' => $createdAt,
            'payload_json' => '{}',
            'content_hash' => str_repeat('0', 64),
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    private function seedRecording(int $store, int $order): void
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->connection->createCommand()->insert('{{%order58_call_sessions}}', [
            'store_source_id' => $store,
            'source_order_id' => $order,
            'call_session_id' => '9876559' . $order,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $session = (int) $this->connection->getLastInsertID();
        $url = 'https://recordings.invalid/aot-' . $order . '.wav';

        $this->connection->createCommand()->insert('{{%order58_call_recordings}}', [
            'session_id' => $session,
            'position' => 0,
            'url' => $url,
            'url_hash' => hash('sha256', $url),
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
    }

    /** Scoped to this test's own stores; never a blanket delete. */
    private function cleanup(): void
    {
        foreach ([self::STORE_A, self::STORE_B] as $store) {
            $sessions = (new Query($this->connection))->select('id')->from('{{%order58_call_sessions}}')
                ->where(['store_source_id' => $store])->column();

            if ($sessions !== []) {
                $this->connection->createCommand()->delete('{{%order58_call_recordings}}', ['session_id' => $sessions])->execute();
            }

            $this->connection->createCommand()->delete('{{%order58_call_sessions}}', ['store_source_id' => $store])->execute();
            $this->connection->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => $store])->execute();
            $this->connection->createCommand()->delete('{{%ai_training_original_orders}}', ['account_id' => $store])->execute();
            $this->connection->createCommand()->delete('{{%order58_orders}}', ['account_id' => $store])->execute();
            $this->connection->createCommand()->delete('{{%order58_stores}}', ['source_id' => $store])->execute();
        }
    }
}
