<?php

declare(strict_types=1);

namespace App\Training\Application;

use App\Ai\OpenAi\Client\SleeperInterface;
use App\Order58\Application\Items\OrderItemMapper;
use App\Order58\Application\Orders\OrderMapper;
use App\Order58\Domain\Orders\Order58Order;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Infrastructure\Db\DbDateTime;
use App\Shared\Order58\PaymentSecretRedactor;
use App\Training\Client\OriginalOrderApiFailed;
use App\Training\Client\OriginalOrderClientInterface;
use App\Training\Domain\OrderSnapshot;
use App\Training\Domain\OriginalOrderRepositoryInterface;
use App\Training\Domain\SyncJob;
use App\Training\Domain\SyncJobRepositoryInterface;
use App\Training\Domain\SyncJobStatus;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_chunk;
use function array_keys;
use function bin2hex;
use function count;
use function hrtime;
use function is_array;
use function json_encode;
use function max;
use function min;
use function random_bytes;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * Runs one Original Order synchronisation from start to finish, inside the request that asked for it.
 *
 *  1. **Orders** — one request for the store's whole date range.
 *  2. **Compare** — one query tells which orders are new, which changed and which are unchanged with
 *     their items already stored. Only the first two kinds, and unchanged orders whose items never
 *     completed, are asked for items.
 *  3. **Items, in chunks of 100** — each chunk's item requests run in parallel (Order58 takes one order
 *     per request), and the chunk is then saved in ONE transaction: the orders and their items
 *     together, with multi-row statements. An order is never stored without its items.
 *  4. **Finish** — the counts, and one row per order recording what happened to it.
 *
 * Nothing waits on purpose except the provider: a 429's Retry-After (bounded) and a 1–2 s pause before
 * asking again after a temporary failure. The dialog reads progress from the job row while this runs.
 */
final readonly class OriginalOrderSyncRunner
{
    /** How often, at most, progress is written while item answers arrive. */
    private const PROGRESS_EVERY_NS = 400_000_000;

    public function __construct(
        private SyncJobRepositoryInterface $jobs,
        private OriginalOrderRepositoryInterface $orders,
        private OriginalOrderClientInterface $client,
        private OrderMapper $orderMapper,
        private OrderItemMapper $itemMapper,
        private ClockInterface $clock,
        /** Waits out a Retry-After or the short retry pause. Never used to slow a healthy sync down. */
        private SleeperInterface $sleeper,
        private LoggerInterface $logger,
        private SyncSettings $settings = new SyncSettings(),
    ) {}

    /** Runs the job if it is still waiting to start; answers the job as it stands afterwards. */
    public function run(int $jobId): ?SyncJob
    {
        $token = bin2hex(random_bytes(16));

        if (!$this->jobs->claim($jobId, $token, $this->clock->now(), $this->heartbeat())) {
            // Already running (another press, another tab) or already finished: nothing to do here.
            return $this->jobs->find($jobId);
        }

        $job = $this->jobs->find($jobId);
        $run = new SyncRunState();

        try {
            if ($job !== null) {
                $this->execute($job, $token, $run);
            }
        } catch (Throwable $e) {
            $this->logger->error('An Original Order synchronisation failed.', [
                'reason' => 'ai_training_sync_failed',
                'job_id' => $jobId,
                'error_class' => $e::class,
            ]);
            $this->jobs->finish(
                $jobId,
                $token,
                SyncJobStatus::Failed,
                $run->totals(),
                $run->outcomes(),
                'The synchronisation stopped on an unexpected error. Orders already saved are kept; sync again to finish.',
                $this->clock->now(),
            );
        }

        return $this->jobs->find($jobId);
    }

    private function execute(SyncJob $job, string $token, SyncRunState $run): void
    {
        $raw = $this->listOrders($job, $token, $run);

        if ($raw === null) {
            return;
        }

        $run->received = count($raw);
        $mapped = [];

        foreach ($raw as $key => $record) {
            // The provider answered for the store it was asked about, or the order is not imported.
            if ((string) ($record['account_id'] ?? '') === (string) $job->accountId) {
                try {
                    // Redacted again at the point of storage, whatever client answered: redaction is
                    // idempotent, so no client can ever bring a CVV or card number into these tables.
                    $order = $this->orderMapper->toOrder($job->accountId, PaymentSecretRedactor::redactKeepingCardLastFour($record));
                    $mapped[$order->sourceOrderId] = $order;
                } catch (Throwable) {
                    ++$run->skipped;
                }
            } else {
                ++$run->skipped;
            }

            unset($raw[$key]);
        }

        $states = $this->orders->statesFor($job->accountId, array_keys($mapped));
        /** @var array<int, Order58Order> $needed */
        $needed = [];

        foreach ($mapped as $orderId => $order) {
            $state = $states[$orderId] ?? null;

            if ($state === null) {
                ++$run->inserted;
                $run->outcome[$orderId] = 'INSERTED';
            } elseif ($state['hash'] !== $order->contentHash) {
                ++$run->updated;
                $run->outcome[$orderId] = 'UPDATED';
            } else {
                ++$run->unchanged;
                $run->outcome[$orderId] = 'UNCHANGED';

                if (self::itemsComplete($state)) {
                    // Nothing changed and its items are stored: no request, no write.
                    ++$run->itemsSkipped;
                    $run->items[$orderId] = 'SKIPPED';

                    continue;
                }
            }

            $needed[$orderId] = $order;
        }

        unset($mapped);
        $run->stage = 'ITEMS';
        $this->progress($job, $token, $run);

        foreach (array_chunk($needed, SyncSettings::CHUNK, true) as $chunk) {
            /** @var array<int, Order58Order> $chunk */
            $answers = $this->fetchItems($job, $token, $run, $chunk);

            if ($answers === null) {
                return; // finished as FAILED: the credential was refused
            }

            $snapshots = [];

            foreach ($chunk as $orderId => $order) {
                $snapshots[] = $this->snapshot($job->accountId, $order, $states[$orderId] ?? null, $answers[$orderId], $run);
            }

            $this->orders->save($job->accountId, $snapshots, $this->clock->now());
            $run->fetchedInChunk = 0;
            $this->progress($job, $token, $run);
        }

        $failed = $run->itemsFailed;
        $this->jobs->finish(
            $job->id,
            $token,
            $failed > 0 ? SyncJobStatus::Partial : SyncJobStatus::Completed,
            $run->totals(),
            $run->outcomes(),
            $failed > 0
                ? sprintf(
                    '%d order%s could not be fetched with %s details and %s not ready for training. Sync again to retry.',
                    $failed,
                    $failed === 1 ? '' : 's',
                    $failed === 1 ? 'its' : 'their',
                    $failed === 1 ? 'is' : 'are',
                )
                : null,
            $this->clock->now(),
        );
    }

    /** @return list<array<array-key, mixed>>|null null when the job was finished as FAILED */
    private function listOrders(SyncJob $job, string $token, SyncRunState $run): ?array
    {
        for ($attempt = 1; ; ++$attempt) {
            $run->listAttempts = $attempt;

            try {
                return $this->client->listOrders($job->accountId, $job->dateFrom, $job->dateTo);
            } catch (OriginalOrderApiFailed $e) {
                $wait = $this->waitFor($e, $attempt, $run);

                if ($wait === null) {
                    $this->jobs->finish($job->id, $token, SyncJobStatus::Failed, $run->totals(), [], $e->getMessage(), $this->clock->now());

                    return null;
                }

                $this->pause($job, $token, $run, $wait);
            }
        }
    }

    /**
     * The items of one chunk, asking again for those that failed temporarily.
     *
     * @param array<int, Order58Order> $chunk
     *
     * @return array<int, array{items: list<array<array-key, mixed>>, hash: string}|OriginalOrderApiFailed>|null
     *         null when the job was finished as FAILED (credential refused or not configured)
     */
    private function fetchItems(SyncJob $job, string $token, SyncRunState $run, array $chunk): ?array
    {
        $pending = array_keys($chunk);
        $attempts = [];
        $results = [];
        $lastWrite = hrtime(true);

        $onAnswer = function () use ($job, $token, $run, &$lastWrite): void {
            ++$run->fetchedInChunk;

            if (hrtime(true) - $lastWrite >= self::PROGRESS_EVERY_NS) {
                $lastWrite = hrtime(true);
                $this->progress($job, $token, $run);
            }
        };

        while ($pending !== []) {
            $answers = $this->client->listItemsFor($job->accountId, $pending, $this->settings->concurrency, $onAnswer);
            $again = [];
            $wait = 0;

            foreach ($pending as $orderId) {
                $answer = $answers[$orderId] ?? OriginalOrderApiFailed::unreachable();

                if (!$answer instanceof OriginalOrderApiFailed) {
                    $results[$orderId] = $answer;

                    continue;
                }

                if ($answer->kind === OriginalOrderApiFailed::AUTH || $answer->kind === OriginalOrderApiFailed::NOT_CONFIGURED) {
                    $this->jobs->finish($job->id, $token, SyncJobStatus::Failed, $run->totals(), $run->outcomes(), $answer->getMessage(), $this->clock->now());

                    return null;
                }

                $attempts[$orderId] = ($attempts[$orderId] ?? 0) + 1;
                $run->attempts[$orderId] = $attempts[$orderId];
                $pause = $this->waitFor($answer, $attempts[$orderId], $run);

                if ($pause === null) {
                    $results[$orderId] = $answer;
                } else {
                    $again[] = $orderId;
                    $wait = max($wait, $pause);
                }
            }

            if ($again !== []) {
                // Answers that will be asked again are not progress yet.
                $run->fetchedInChunk = max(0, $run->fetchedInChunk - count($again));
                $this->pause($job, $token, $run, $wait);
            }

            $pending = $again;
        }

        return $results;
    }

    /**
     * How long to wait before asking again, or null to give up.
     *
     * A 429 waits for the provider's Retry-After (bounded, and bounded in total) and spends no attempt;
     * a temporary failure waits 1–2 s and spends one; anything else is final.
     */
    private function waitFor(OriginalOrderApiFailed $e, int $attempt, SyncRunState $run): ?int
    {
        if ($e->kind === OriginalOrderApiFailed::RATE_LIMITED) {
            $wait = min(SyncSettings::MAX_RATE_LIMIT_WAIT_SECONDS, max(1, $e->retryAfterSeconds ?? 5));

            if ($run->rateLimitWaited + $wait > SyncSettings::MAX_TOTAL_RATE_LIMIT_WAIT_SECONDS) {
                return null;
            }

            $run->rateLimitWaited += $wait;

            return $wait;
        }

        if ($e->isTransient() && $attempt < $this->settings->maxAttempts) {
            return $this->settings->retryPauseSeconds($attempt);
        }

        return null;
    }

    private function pause(SyncJob $job, string $token, SyncRunState $run, int $seconds): void
    {
        // The dialog shows the wait while it lasts; the heartbeat covers it.
        $run->retryAfter = DbDateTime::format($this->clock->now()->modify('+' . $seconds . ' seconds'));
        $this->progress($job, $token, $run, $seconds);
        $this->sleeper->sleep($seconds);
        $run->retryAfter = null;
    }

    /**
     * @param array{hash: string, itemsStatus: string, itemsHash: ?string, itemsSyncedAt: ?DateTimeImmutable, updatedAt: ?int}|null $state
     * @param array{items: list<array<array-key, mixed>>, hash: string}|OriginalOrderApiFailed $answer
     */
    private function snapshot(int $accountId, Order58Order $order, ?array $state, array|OriginalOrderApiFailed $answer, SyncRunState $run): OrderSnapshot
    {
        $exists = $state !== null;
        $orderId = $order->sourceOrderId;

        if ($answer instanceof OriginalOrderApiFailed) {
            return $this->failed($run, $order, $exists, $answer->getMessage());
        }

        try {
            $items = [];

            // The mapper refuses a line that names another order, so one order's lines are never filed
            // under another; that fails this order alone and keeps its stored snapshot.
            foreach ($answer['items'] as $position => $raw) {
                $raw = PaymentSecretRedactor::redact($raw);

                // The redactor may hand `data` back decoded; the mapper stores it as the provider's string.
                if (is_array($raw['data'] ?? null)) {
                    $raw['data'] = json_encode($raw['data'], JSON_THROW_ON_ERROR);
                }

                $items[] = $this->itemMapper->toItem($accountId, $orderId, $raw, $position);
            }
        } catch (Throwable $e) {
            return $this->failed($run, $order, $exists, 'The order\'s items could not be read: ' . $e->getMessage());
        }

        ++$run->itemsSynced;
        $run->items[$orderId] = $items === [] ? 'EMPTY' : 'SYNCED';

        return OrderSnapshot::complete($order, $exists, $items, $answer['hash'], ($state['itemsHash'] ?? null) !== $answer['hash']);
    }

    private function failed(SyncRunState $run, Order58Order $order, bool $exists, string $error): OrderSnapshot
    {
        $orderId = $order->sourceOrderId;
        ++$run->itemsFailed;
        $run->items[$orderId] = 'FAILED';
        $run->errors[$orderId] = $error;

        // An existing order whose new version could not be completed keeps its old, consistent version.
        if ($exists && ($run->outcome[$orderId] ?? null) === 'UPDATED') {
            --$run->updated;
            ++$run->unchanged;
            $run->outcome[$orderId] = 'UNCHANGED';
        }

        return OrderSnapshot::failed($order, $exists, $error);
    }

    private function progress(SyncJob $job, string $token, SyncRunState $run, int $extraSeconds = 0): void
    {
        $this->jobs->progress(
            $job->id,
            $token,
            $run->counters() + ['retry_after' => $run->retryAfter],
            $this->clock->now(),
            $this->heartbeat($extraSeconds),
        );
    }

    private function heartbeat(int $extraSeconds = 0): DateTimeImmutable
    {
        return $this->clock->now()->modify('+' . (SyncSettings::HEARTBEAT_SECONDS + $extraSeconds) . ' seconds');
    }

    /**
     * Whether an unchanged order's stored items can be trusted without asking again: they were stored
     * completely, after the order's own last update.
     *
     * @param array{hash: string, itemsStatus: string, itemsHash: ?string, itemsSyncedAt: ?DateTimeImmutable, updatedAt: ?int} $state
     */
    private static function itemsComplete(array $state): bool
    {
        if ($state['itemsSyncedAt'] === null || ($state['itemsStatus'] !== 'SYNCED' && $state['itemsStatus'] !== 'EMPTY')) {
            return false;
        }

        return $state['updatedAt'] === null || $state['itemsSyncedAt']->getTimestamp() >= $state['updatedAt'];
    }
}
