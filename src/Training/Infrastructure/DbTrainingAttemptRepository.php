<?php

declare(strict_types=1);

namespace App\Training\Infrastructure;

use App\Shared\Application\Impersonation\ImpersonationMarker;
use App\Shared\Infrastructure\Db\DbDateTime;
use App\Training\Domain\TrainingAttempt;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Query\Query;

use function bin2hex;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function random_bytes;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;

/**
 * `ai_training_attempts`: one row per training attempt. Every attempt is its own row — a second try by
 * the same person, or a try by someone else, never overwrites one that came before.
 */
final readonly class DbTrainingAttemptRepository
{
    private const TABLE = '{{%ai_training_attempts}}';

    public function __construct(
        private ConnectionInterface $connection,
        /** Set only while an administrator is impersonating: stamps `impersonation_session_id` on a new attempt. */
        private ImpersonationMarker $impersonation = new ImpersonationMarker(),
    ) {}

    /**
     * The person's open attempt on this order, or a new one. A double click or a second tab resumes the
     * same attempt: a UNIQUE key allows one open attempt per person and order.
     *
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $scenario
     */
    public function openOrCreate(
        string $source,
        int $accountId,
        int $sourceOrderId,
        string $actorType,
        int $actorId,
        string $actorName,
        array $expected,
        array $scenario,
        DateTimeImmutable $now,
    ): TrainingAttempt {
        $open = $this->openFor($source, $accountId, $sourceOrderId, $actorType, $actorId);

        if ($open !== null) {
            return $open;
        }

        $ts = DbDateTime::format($now);

        try {
            $this->connection->createCommand()->insert(self::TABLE, [
                'public_id' => bin2hex(random_bytes(16)),
                'source' => $source,
                'account_id' => $accountId,
                'source_order_id' => $sourceOrderId,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'actor_name' => $actorName,
                // Which administrator impersonation created it, or NULL when the user did.
                'impersonation_session_id' => $this->impersonation->sessionId(),
                'status' => 'OPEN',
                'call_status' => 'NOT_STARTED',
                'expected_json' => self::json($expected),
                'scenario_json' => self::json($scenario),
                'state_json' => self::json(['next' => 0, 'connects' => 0]),
                'transcript_json' => '[]',
                'created_at' => $ts,
                'updated_at' => $ts,
            ])->execute();
        } catch (IntegrityException) {
            // The other click won: resume theirs.
        }

        return $this->openFor($source, $accountId, $sourceOrderId, $actorType, $actorId)
            ?? throw new \RuntimeException('The training attempt could not be created.');
    }

    public function find(string $publicId): ?TrainingAttempt
    {
        $row = (new Query($this->connection))->from(self::TABLE)->where(['public_id' => $publicId])->one();

        return is_array($row) ? TrainingAttempt::fromRow($row) : null;
    }

    /** @param array<string, mixed> $columns */
    public function update(int $id, array $columns, DateTimeImmutable $now): void
    {
        foreach (['expected_json', 'scenario_json', 'state_json', 'transcript_json', 'result_json'] as $json) {
            if (isset($columns[$json]) && is_array($columns[$json])) {
                $columns[$json] = self::json($columns[$json]);
            }
        }

        $this->connection->createCommand()->update(self::TABLE, $columns + ['updated_at' => DbDateTime::format($now)], ['id' => $id])->execute();
    }

    /**
     * Save a result once: only while the attempt is still open, so a second request never re-scores it.
     *
     * @param array<string, mixed> $columns
     *
     * @return bool whether THIS call completed it
     */
    public function complete(int $id, array $columns, DateTimeImmutable $now): bool
    {
        if (isset($columns['result_json']) && is_array($columns['result_json'])) {
            $columns['result_json'] = self::json($columns['result_json']);
        }

        return $this->connection->createCommand()->update(
            self::TABLE,
            ['status' => 'COMPLETED'] + $columns + ['updated_at' => DbDateTime::format($now)],
            ['id' => $id, 'status' => ['OPEN', 'AWAITING']],
        )->execute() === 1;
    }

    /**
     * Hand out the next item the customer has not mentioned yet, atomically: two tool calls at once
     * never hand out the same item twice or skip one.
     *
     * @return array{index: int, total: int}|null the item's index, or null when every item was given
     */
    public function takeNextItem(int $id, int $total, DateTimeImmutable $now): ?array
    {
        return $this->connection->transaction(function (ConnectionInterface $db) use ($id, $total, $now): ?array {
            $state = $db->createCommand('SELECT state_json FROM ' . self::TABLE . ' WHERE id = :id FOR UPDATE', [':id' => $id])->queryScalar();
            $decoded = is_string($state) ? json_decode($state, true) : null;
            $decoded = is_array($decoded) ? $decoded : [];
            $next = (int) ($decoded['next'] ?? 0);

            if ($next >= $total) {
                return null;
            }

            $decoded['next'] = $next + 1;
            $db->createCommand()->update(self::TABLE, [
                'state_json' => self::json($decoded),
                'updated_at' => DbDateTime::format($now),
            ], ['id' => $id])->execute();

            return ['index' => $next, 'total' => $total];
        });
    }

    /**
     * The attempts on one order, oldest first — every attempt of everyone, or one person's only.
     *
     * @return list<TrainingAttempt>
     */
    /**
     * @param string|list<string>|null $actorType one recorded type, or several that belong to one person
     *                                            (agent and trainee — see AttemptOwnership)
     */
    public function forOrder(string $source, int $accountId, int $sourceOrderId, string|array|null $actorType = null, ?int $actorId = null): array
    {
        $query = (new Query($this->connection))
            ->from(self::TABLE)
            ->where(['source' => $source, 'account_id' => $accountId, 'source_order_id' => $sourceOrderId])
            ->andWhere(['<>', 'status', 'CANCELLED'])
            ->orderBy(['id' => SORT_ASC]);

        if ($actorType !== null) {
            $query->andWhere(['actor_type' => $actorType, 'actor_id' => $actorId]);
        }

        $attempts = [];

        foreach ($query->all() as $row) {
            if (is_array($row)) {
                $attempts[] = TrainingAttempt::fromRow($row);
            }
        }

        return $attempts;
    }

    /**
     * Attempt counts for a page of orders in ONE query — never one per row.
     *
     * @param list<array{0: string, 1: int, 2: int}> $orders    source, account, order
     * @param string|list<string>|null           $actorType one recorded type, or several that belong to one person
     *
     * @return array<string, int> "source|account|order" => attempts
     */
    public function countsFor(array $orders, string|array|null $actorType = null, ?int $actorId = null): array
    {
        if ($orders === []) {
            return [];
        }

        $or = ['or'];

        foreach ($orders as [$source, $account, $order]) {
            $or[] = ['source' => $source, 'account_id' => $account, 'source_order_id' => $order];
        }

        $query = (new Query($this->connection))
            ->select(['source', 'account_id', 'source_order_id', 'n' => 'COUNT(*)'])
            ->from(self::TABLE)
            ->where($or)
            ->andWhere(['<>', 'status', 'CANCELLED'])
            ->groupBy(['source', 'account_id', 'source_order_id']);

        if ($actorType !== null) {
            $query->andWhere(['actor_type' => $actorType, 'actor_id' => $actorId]);
        }

        $counts = [];

        foreach ($query->all() as $row) {
            if (is_array($row)) {
                $counts[(string) $row['source'] . '|' . (string) $row['account_id'] . '|' . (string) $row['source_order_id']] = (int) $row['n'];
            }
        }

        return $counts;
    }

    /**
     * One person's latest completed, scored attempt per order for a page of orders, in ONE query — never one
     * per row, and never re-scored: the score saved when the attempt was completed. "Latest" is the attempt
     * completed last; an open, awaiting or cancelled attempt, or a completed one without a score, never
     * replaces it.
     *
     * @param list<array{0: string, 1: int, 2: int}> $orders    source, account, order
     * @param string|list<string>                $actorType one recorded type, or several that belong to one person
     *
     * @return array<string, float> "source|account|order" => score; an order with no such attempt is absent
     */
    public function latestScoresFor(array $orders, string|array $actorType, int $actorId): array
    {
        if ($orders === []) {
            return [];
        }

        $or = ['or'];

        foreach ($orders as [$source, $account, $order]) {
            $or[] = ['source' => $source, 'account_id' => $account, 'source_order_id' => $order];
        }

        $rows = (new Query($this->connection))
            ->select(['source', 'account_id', 'source_order_id', 'score'])
            ->from(self::TABLE)
            ->where($or)
            ->andWhere(['actor_type' => $actorType, 'actor_id' => $actorId, 'status' => 'COMPLETED'])
            ->andWhere(['not', ['score' => null]])
            ->orderBy(['finished_at' => SORT_DESC, 'id' => SORT_DESC])
            ->all();

        $scores = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                // Newest first, so the first row of each order is its latest.
                $scores[(string) $row['source'] . '|' . (string) $row['account_id'] . '|' . (string) $row['source_order_id']] ??= (float) $row['score'];
            }
        }

        return $scores;
    }

    private function openFor(string $source, int $accountId, int $sourceOrderId, string $actorType, int $actorId): ?TrainingAttempt
    {
        $row = (new Query($this->connection))
            ->from(self::TABLE)
            ->where([
                'source' => $source,
                'account_id' => $accountId,
                'source_order_id' => $sourceOrderId,
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'status' => ['OPEN', 'AWAITING'],
            ])
            ->one();

        return is_array($row) ? TrainingAttempt::fromRow($row) : null;
    }

    /** @param array<array-key, mixed> $value */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
