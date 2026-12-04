<?php

declare(strict_types=1);

namespace App\Training\Infrastructure;

use App\Shared\Infrastructure\Db\DbDateTime;
use App\Training\Application\SyncSettings;
use App\Training\Domain\SyncDateRange;
use App\Training\Domain\SyncJob;
use App\Training\Domain\SyncJobRepositoryInterface;
use App\Training\Domain\SyncJobStatus;
use DateTimeImmutable;
use RuntimeException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Query\Query;

use function array_chunk;
use function is_array;
use function is_numeric;
use function mb_substr;

/**
 * `ai_training_sync_jobs` (one row per sync) and `ai_training_sync_job_orders` (what each sync did to
 * each order, written once, in bulk, when it finishes).
 *
 * One running sync per store is a UNIQUE key on a generated column that is the store id while the row is
 * PENDING or RUNNING and NULL otherwise — so two presses at the same instant cannot both start one.
 */
final readonly class DbSyncJobRepository implements SyncJobRepositoryInterface
{
    private const JOBS = '{{%ai_training_sync_jobs}}';
    private const JOB_ORDERS = '{{%ai_training_sync_job_orders}}';
    private const ACTIVE = ['PENDING', 'RUNNING'];
    private const SHOWN_FAILURES = 10;

    public function __construct(private ConnectionInterface $connection) {}

    public function createOrJoin(int $accountId, SyncDateRange $range, string $requestedByType, int $requestedById, DateTimeImmutable $now): array
    {
        $this->closeInterrupted($now);
        $active = $this->activeId($accountId);

        if ($active !== null) {
            return [$active, true];
        }

        $ts = DbDateTime::format($now);

        try {
            $this->connection->createCommand()->insert(self::JOBS, [
                'account_id' => $accountId,
                'date_from' => $range->from,
                'date_to' => $range->to,
                'status' => 'PENDING',
                'stage' => 'LIST',
                'requested_by_type' => $requestedByType,
                'requested_by_id' => $requestedById,
                // A heartbeat from the start, so a request that dies before claiming it never blocks the store.
                'lease_expires_at' => DbDateTime::format($now->modify('+' . SyncSettings::HEARTBEAT_SECONDS . ' seconds')),
                'created_at' => $ts,
                'updated_at' => $ts,
            ])->execute();
        } catch (IntegrityException) {
            // Somebody else started this store's sync between the check and the insert: join theirs.
            $active = $this->activeId($accountId);

            if ($active !== null) {
                return [$active, true];
            }

            throw new RuntimeException('The synchronisation could not be created.');
        }

        return [(int) $this->connection->getLastInsertID(), false];
    }

    public function find(int $id): ?SyncJob
    {
        $row = (new Query($this->connection))->from(self::JOBS)->where(['id' => $id])->one();

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function active(DateTimeImmutable $now): array
    {
        $jobs = [];

        foreach ((new Query($this->connection))
            ->from(self::JOBS)
            ->where(['status' => self::ACTIVE])
            ->andWhere(['>=', 'lease_expires_at', DbDateTime::format($now)])
            ->orderBy(['id' => SORT_ASC])
            ->all() as $row) {
            if (is_array($row)) {
                $jobs[] = $this->hydrate($row);
            }
        }

        return $jobs;
    }

    public function closeInterrupted(DateTimeImmutable $now): int
    {
        $ts = DbDateTime::format($now);

        return $this->connection->createCommand()->update(
            self::JOBS,
            [
                'status' => 'FAILED',
                'stage' => 'DONE',
                'error_summary' => 'The synchronisation was interrupted before it finished. Sync again: orders already stored are kept, and only what is missing is fetched.',
                'lease_token' => null,
                'lease_expires_at' => null,
                'retry_after' => null,
                'finished_at' => $ts,
                'updated_at' => $ts,
            ],
            [
                'and',
                ['status' => self::ACTIVE],
                ['or', ['lease_expires_at' => null], ['<', 'lease_expires_at', $ts]],
            ],
        )->execute();
    }

    public function claim(int $id, string $token, DateTimeImmutable $now, DateTimeImmutable $heartbeatUntil): bool
    {
        $ts = DbDateTime::format($now);

        return $this->connection->createCommand()->update(
            self::JOBS,
            [
                'status' => 'RUNNING',
                'lease_token' => $token,
                'lease_expires_at' => DbDateTime::format($heartbeatUntil),
                'started_at' => $ts,
                'updated_at' => $ts,
            ],
            ['id' => $id, 'status' => 'PENDING'],
        )->execute() === 1;
    }

    public function progress(int $id, string $token, array $counters, DateTimeImmutable $now, DateTimeImmutable $heartbeatUntil): void
    {
        $this->connection->createCommand()->update(
            self::JOBS,
            $counters + [
                'lease_expires_at' => DbDateTime::format($heartbeatUntil),
                'updated_at' => DbDateTime::format($now),
            ],
            ['id' => $id, 'lease_token' => $token],
        )->execute();
    }

    public function finish(int $id, string $token, SyncJobStatus $status, array $counters, array $orders, ?string $message, DateTimeImmutable $now): void
    {
        $ts = DbDateTime::format($now);

        $this->connection->transaction(function (ConnectionInterface $db) use ($id, $token, $status, $counters, $orders, $message, $ts): void {
            $accountId = (new Query($db))->select('account_id')->from(self::JOBS)->where(['id' => $id])->scalar();

            foreach (array_chunk($orders, 500) as $chunk) {
                $rows = [];

                foreach ($chunk as $order) {
                    $rows[] = [
                        $id, (int) $accountId, $order['order'], $order['outcome'], $order['items'], $order['attempts'],
                        $order['error'] === null ? null : mb_substr($order['error'], 0, 255), $ts, $ts,
                    ];
                }

                $db->createCommand()->insertBatch(self::JOB_ORDERS, $rows, [
                    'job_id', 'account_id', 'source_order_id', 'order_outcome', 'items_state', 'items_attempts',
                    'items_error', 'created_at', 'updated_at',
                ])->execute();
            }

            $db->createCommand()->update(self::JOBS, [
                'status' => $status->value,
                'stage' => 'DONE',
                'error_summary' => $message === null ? null : mb_substr($message, 0, 500),
                'lease_token' => null,
                'lease_expires_at' => null,
                'retry_after' => null,
                'finished_at' => $ts,
                'updated_at' => $ts,
            ] + $counters, ['id' => $id, 'lease_token' => $token])->execute();
        });
    }

    private function activeId(int $accountId): ?int
    {
        $value = (new Query($this->connection))
            ->select('id')
            ->from(self::JOBS)
            ->where(['account_id' => $accountId, 'status' => self::ACTIVE])
            ->scalar();

        return is_numeric($value) ? (int) $value : null;
    }

    /** @return list<array{order: int, error: string}> */
    private function failedOrders(int $id): array
    {
        $failed = [];

        foreach ((new Query($this->connection))
            ->select(['source_order_id', 'items_error'])
            ->from(self::JOB_ORDERS)
            ->where(['job_id' => $id, 'items_state' => 'FAILED'])
            ->orderBy(['source_order_id' => SORT_ASC])
            ->limit(self::SHOWN_FAILURES)
            ->all() as $row) {
            if (is_array($row)) {
                $failed[] = ['order' => (int) $row['source_order_id'], 'error' => (string) ($row['items_error'] ?? '')];
            }
        }

        return $failed;
    }

    /** @param array<array-key, mixed> $row */
    private function hydrate(array $row): SyncJob
    {
        $id = (int) $row['id'];
        $status = SyncJobStatus::from((string) $row['status']);

        return new SyncJob(
            id: $id,
            accountId: (int) $row['account_id'],
            dateFrom: (string) $row['date_from'],
            dateTo: (string) $row['date_to'],
            status: $status,
            stage: (string) $row['stage'],
            ordersReceived: (int) $row['orders_received'],
            ordersInserted: (int) $row['orders_inserted'],
            ordersUpdated: (int) $row['orders_updated'],
            ordersUnchanged: (int) $row['orders_unchanged'],
            ordersSkipped: (int) $row['orders_skipped'],
            itemsSynced: (int) $row['items_synced'],
            itemsSkipped: (int) $row['items_skipped'],
            itemsFailed: (int) $row['items_failed'],
            errorSummary: isset($row['error_summary']) ? (string) $row['error_summary'] : null,
            retryAfter: DbDateTime::parseNullable(isset($row['retry_after']) ? (string) $row['retry_after'] : null),
            startedAt: DbDateTime::parseNullable(isset($row['started_at']) ? (string) $row['started_at'] : null),
            finishedAt: DbDateTime::parseNullable(isset($row['finished_at']) ? (string) $row['finished_at'] : null),
            failedOrders: $status->isFinished() && (int) $row['items_failed'] > 0 ? $this->failedOrders($id) : [],
        );
    }
}
