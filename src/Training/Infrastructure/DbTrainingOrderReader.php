<?php

declare(strict_types=1);

namespace App\Training\Infrastructure;

use App\Shared\Web\Actor\PracticeStoreScope;
use App\Training\Domain\OrderAttemptsFilter;
use App\Training\Domain\OrderSource;
use App\Training\Domain\OrderTypeLabel;
use App\Training\Domain\TrainingOrder;
use App\Training\Domain\TrainingOrderQuery;
use App\Training\Domain\TrainingOrderReaderInterface;
use App\Training\Domain\TrainingProgress;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

use function array_map;
use function array_unique;
use function array_values;
use function implode;
use function is_array;
use function is_numeric;
use function max;

/**
 * The AI Order Training listing, entirely in SQL.
 *
 * ## Two tables, one listing
 *
 * Original Orders come from `ai_training_original_orders`, Case Orders from the existing
 * `order58_orders`. "All Orders" is both, each order once: every Original Order, plus the Case Orders the
 * Original table does not hold — so an order the provider returned through both APIs is one row, marked
 * as in both. The union is paged by the database: each half is sorted and cut to `offset + limit` rows
 * before the two are merged, so no page ever reads more than it shows.
 *
 * Aliases are prefixed `t…`: the agent scope's SQL uses `c`, `j`, `o`, `cs` and `cr` inside its own
 * subqueries, and an outer alias of the same name would be shadowed there.
 *
 * Neither half reads `payload_json` or any item: the row shows six facts, and readiness needs only the
 * phone and the store's host. Store names and hosts are read in one query for the page's stores, so there
 * is no per-row lookup.
 *
 * ## Sorting and paging
 *
 * Newest first by Order58's creation time, then order number, then store — deterministic, so a page never
 * repeats or skips a row between requests. The Original table has indexes for both the all-stores and
 * the one-store ordering; Case Orders use the mirror's existing `(account_id, source_created_at)` index.
 */
final readonly class DbTrainingOrderReader implements TrainingOrderReaderInterface
{
    private const ORIGINAL = 'ai_training_original_orders';
    private const CASE = 'order58_orders';

    public function __construct(private ConnectionInterface $connection) {}

    public function page(TrainingOrderQuery $query, bool $agentScope): array
    {
        $limit = $query->perPage;
        $offset = $query->offset();
        $order = ' ORDER BY `created_at` DESC, `source_order_id` DESC, `account_id` DESC';

        if ($query->source === OrderSource::All) {
            $cut = $offset + $limit;
            [$originalSql, $originalParams] = $this->branch(OrderSource::Original, $query, $agentScope, 'tor');
            [$caseSql, $caseParams] = $this->branch(OrderSource::Case, $query, $agentScope, 'tco', excludeOriginal: true);

            $sql = 'SELECT * FROM ((' . $originalSql . $order . ' LIMIT ' . $cut . ') UNION ALL ('
                . $caseSql . $order . ' LIMIT ' . $cut . ')) `u`' . $order . ' LIMIT ' . $limit . ' OFFSET ' . $offset;
            $params = $originalParams + $caseParams;
        } else {
            [$sql, $params] = $this->branch($query->source, $query, $agentScope, 'tor');
            $sql .= $order . ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }

        return $this->hydrate($this->connection->createCommand($sql, $params)->queryAll());
    }

    public function count(TrainingOrderQuery $query, bool $agentScope): int
    {
        if ($query->source === OrderSource::All) {
            [$originalSql, $originalParams] = $this->branch(OrderSource::Original, $query, $agentScope, 'tor', countOnly: true);
            [$caseSql, $caseParams] = $this->branch(OrderSource::Case, $query, $agentScope, 'tco', countOnly: true, excludeOriginal: true);

            return (int) $this->connection->createCommand($originalSql, $originalParams)->queryScalar()
                + (int) $this->connection->createCommand($caseSql, $caseParams)->queryScalar();
        }

        [$sql, $params] = $this->branch($query->source, $query, $agentScope, 'tor', countOnly: true);

        return (int) $this->connection->createCommand($sql, $params)->queryScalar();
    }

    public function progressCounts(TrainingOrderQuery $query, bool $agentScope, array $actorTypes, int $actorId): array
    {
        $query = $query->withProgress(null);
        $counts = ['not_started' => 0, 'in_progress' => 0, 'completed' => 0, 'cancelled' => 0];
        $branches = match ($query->source) {
            OrderSource::All => [[OrderSource::Original, 'tor', false], [OrderSource::Case, 'tco', true]],
            default => [[$query->source, 'tor', false]],
        };

        foreach ($branches as [$source, $alias, $excludeOriginal]) {
            $table = $source === OrderSource::Original ? self::ORIGINAL : self::CASE;
            [$where, $params] = $this->conditions($query, $agentScope, $alias, $excludeOriginal);
            [$mine, $mineParams] = $this->progressSql($source, $actorTypes, $actorId, ':' . $alias);
            $sql = 'SELECT `txp`.`progress`, COUNT(*) AS `n` FROM (' . $mine . ') `txp` JOIN `' . $table . '` `' . $alias . '`'
                . " ON `$alias`.`account_id` = `txp`.`account_id` AND `$alias`.`source_order_id` = `txp`.`source_order_id`"
                . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' GROUP BY `txp`.`progress`';

            foreach ($this->connection->createCommand($sql, $mineParams + $params)->queryAll() as $row) {
                $progress = TrainingProgress::tryFrom((string) $row['progress']);

                if ($progress !== null) {
                    $counts[$progress->value] += (int) $row['n'];
                }
            }
        }

        $counts['not_started'] = max(0, $this->count($query, $agentScope) - $counts['in_progress'] - $counts['completed'] - $counts['cancelled']);

        return $counts;
    }

    public function find(OrderSource $source, int $accountId, int $sourceOrderId, bool $agentScope): ?TrainingOrder
    {
        if ($source === OrderSource::All) {
            return null;
        }

        $table = $source === OrderSource::Original ? self::ORIGINAL : self::CASE;
        [$sql, $params] = $this->select($source, 'tfx', $table);
        $sql .= ' WHERE `tfx`.`account_id` = :fa AND `tfx`.`source_order_id` = :fo';
        $params += [':fa' => $accountId, ':fo' => $sourceOrderId];

        if ($agentScope) {
            $sql .= ' AND ' . PracticeStoreScope::storeSql('tfx', 'account_id');
        }

        $rows = $this->hydrate($this->connection->createCommand($sql . ' LIMIT 1', $params)->queryAll());

        return $rows[0] ?? null;
    }

    /**
     * One half of the listing: its SELECT with every filter applied.
     *
     * @return array{0: string, 1: array<non-empty-string, int|string>}
     */
    private function branch(
        OrderSource $source,
        TrainingOrderQuery $query,
        bool $agentScope,
        string $alias,
        bool $countOnly = false,
        bool $excludeOriginal = false,
    ): array {
        $table = $source === OrderSource::Original ? self::ORIGINAL : self::CASE;
        // Placeholders are prefixed per half, so the two halves of a union cannot collide.
        $p = ':' . $alias;

        [$sql, $params] = $countOnly
            ? ['SELECT COUNT(*) FROM `' . $table . '` `' . $alias . '`', []]
            : $this->select($source, $alias, $table);

        [$where, $bound] = $this->conditions($query, $agentScope, $alias, $excludeOriginal);
        $params += $bound;

        if ($query->progress !== null) {
            // "Not started" is everything without a counted attempt, so it is the complement of the other three.
            $notStarted = $query->progress->progress === TrainingProgress::NotStarted;
            [$mine, $mineParams] = $this->progressSql($source, $query->progress->actorTypes, $query->progress->actorId, $p);
            $where[] = "(`$alias`.`account_id`, `$alias`.`source_order_id`) " . ($notStarted ? 'NOT IN' : 'IN')
                . ' (SELECT `txp`.`account_id`, `txp`.`source_order_id` FROM (' . $mine . ') `txp`'
                . ($notStarted ? '' : " WHERE `txp`.`progress` = {$p}progress") . ')';
            $params += $mineParams + ($notStarted ? [] : ["{$p}progress" => $query->progress->progress->value]);
        }

        if ($query->attempts !== null) {
            // Everybody's attempts on this order, counted as DbTrainingAttemptRepository::countsFor() counts them for the
            // Results column, so the filter and the row always agree.
            $where[] = ($query->attempts === OrderAttemptsFilter::None ? 'NOT ' : '')
                . 'EXISTS (SELECT 1 FROM `ai_training_attempts` `txa` WHERE `txa`.`account_id` = `' . $alias . '`.`account_id`'
                . ' AND `txa`.`source_order_id` = `' . $alias . "`.`source_order_id` AND `txa`.`source` = {$p}attemptSource AND "
                . ($query->attempts === OrderAttemptsFilter::Results ? "`txa`.`status` = 'COMPLETED'" : "(`txa`.`status` = 'COMPLETED' OR `txa`.`call_started_at` IS NOT NULL)")
                . ')';
            $params["{$p}attemptSource"] = $source->value;
        }

        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        return [$sql, $params];
    }

    /**
     * Every filter of the listing except the person's own progress.
     *
     * @return array{0: list<string>, 1: array<non-empty-string, int|string>}
     */
    private function conditions(TrainingOrderQuery $query, bool $agentScope, string $alias, bool $excludeOriginal): array
    {
        $p = ':' . $alias;
        $where = [];
        $params = [];

        if ($query->store !== null) {
            $where[] = "`$alias`.`account_id` = {$p}store";
            $params["{$p}store"] = $query->store;
        }

        if ($query->orderNumber !== null) {
            $where[] = "`$alias`.`source_order_id` = {$p}order";
            $params["{$p}order"] = $query->orderNumber;
        }

        if ($query->type !== null) {
            $in = [];

            foreach (OrderTypeLabel::rawValuesFor($query->type) as $i => $value) {
                $in[] = "{$p}type$i";
                $params["{$p}type$i"] = $value;
            }

            $where[] = "LOWER(`$alias`.`type`) IN (" . implode(', ', $in) . ')';
        }

        if ($query->createdFrom !== null) {
            $where[] = "`$alias`.`source_created_at` >= {$p}from";
            $params["{$p}from"] = $query->createdFrom;
        }

        if ($query->createdBefore !== null) {
            $where[] = "`$alias`.`source_created_at` < {$p}before";
            $params["{$p}before"] = $query->createdBefore;
        }

        if ($excludeOriginal) {
            $where[] = 'NOT EXISTS (SELECT 1 FROM `' . self::ORIGINAL . "` `txo` WHERE `txo`.`account_id` = `$alias`.`account_id`"
                . " AND `txo`.`source_order_id` = `$alias`.`source_order_id`)";
        }

        if ($agentScope) {
            $where[] = PracticeStoreScope::storeSql($alias, 'account_id');
        }

        return [$where, $params];
    }

    /**
     * One person's counted trainings, one row per order with its progress — the same reading as
     * `DbTrainingAttemptRepository::trainingStatesFor()` (see {@see TrainingProgress}): a started, unfinished
     * training first, otherwise the newest outcome; drafts (no call yet) are not in it. Small: the person's own
     * rows only, through `ix_ai_training_attempts_actor`.
     *
     * @param non-empty-list<string> $actorTypes
     *
     * @return array{0: string, 1: array<non-empty-string, int|string>}
     */
    private function progressSql(OrderSource $source, array $actorTypes, int $actorId, string $p): array
    {
        $params = ["{$p}actor" => $actorId, "{$p}src" => $source->value];
        $types = [];

        foreach ($actorTypes as $i => $type) {
            $types[] = "{$p}actorType$i";
            $params["{$p}actorType$i"] = $type;
        }

        $open = "`status` IN ('OPEN', 'AWAITING') AND `call_started_at` IS NOT NULL";
        $cancelled = "`status` = 'CANCELLED' AND `call_started_at` IS NOT NULL";
        $sql = 'SELECT `account_id`, `source_order_id`, CASE'
            . " WHEN MAX($open) = 1 THEN 'in_progress'"
            . " WHEN MAX(IF(`status` = 'COMPLETED', `id`, 0)) > MAX(IF($cancelled, `id`, 0)) THEN 'completed'"
            . " ELSE 'cancelled' END AS `progress`"
            . ' FROM `ai_training_attempts`'
            . " WHERE `actor_id` = {$p}actor AND `actor_type` IN (" . implode(', ', $types) . ") AND `source` = {$p}src"
            . " AND (`status` = 'COMPLETED' OR `call_started_at` IS NOT NULL)"
            . ' GROUP BY `account_id`, `source_order_id`';

        return [$sql, $params];
    }

    /**
     * The columns a row needs, the same names from either table.
     *
     * @return array{0: string, 1: array<non-empty-string, int|string>}
     */
    private function select(OrderSource $source, string $alias, string $table): array
    {
        $other = $source === OrderSource::Original ? self::CASE : self::ORIGINAL;
        $inOther = '(EXISTS (SELECT 1 FROM `' . $other . "` `txm` WHERE `txm`.`account_id` = `$alias`.`account_id`"
            . " AND `txm`.`source_order_id` = `$alias`.`source_order_id`))";

        $sql = 'SELECT '
            . ($source === OrderSource::Original ? "'original'" : "'case'") . ' AS `src`, '
            . "`$alias`.`account_id`, `$alias`.`source_order_id`, `$alias`.`type`, "
            . "`$alias`.`source_created_at` AS `created_at`, `$alias`.`timezone`, `$alias`.`reservation_phone` AS `phone`, "
            // The order's own final total, as Order58 sent it (both tables keep it): what Total Amount shows.
            . "`$alias`.`total_amount`, "
            . ($source === OrderSource::Original ? "`$alias`.`items_status`" : 'NULL') . ' AS `items_status`, '
            . ($source === OrderSource::Original ? "1 AS `in_original`, $inOther AS `in_case`" : "$inOther AS `in_original`, 1 AS `in_case`")
            . ' FROM `' . $table . '` `' . $alias . '`';

        return [$sql, []];
    }

    /**
     * @param list<array<array-key, mixed>> $rows
     *
     * @return list<TrainingOrder>
     */
    private function hydrate(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $stores = $this->stores(array_values(array_unique(array_map(
            static fn(array $row): int => (int) $row['account_id'],
            $rows,
        ))));

        $orders = [];

        foreach ($rows as $row) {
            $accountId = (int) $row['account_id'];
            $store = $stores[$accountId] ?? null;

            $orders[] = new TrainingOrder(
                source: OrderSource::from((string) $row['src']),
                accountId: $accountId,
                sourceOrderId: (int) $row['source_order_id'],
                storeName: $store['name'] ?? '',
                type: isset($row['type']) ? (string) $row['type'] : null,
                createdAt: is_numeric($row['created_at'] ?? null) ? (int) $row['created_at'] : null,
                timezone: isset($row['timezone']) ? (string) $row['timezone'] : null,
                inOriginal: (int) $row['in_original'] === 1,
                inCase: (int) $row['in_case'] === 1,
                itemsStatus: isset($row['items_status']) ? (string) $row['items_status'] : null,
                totalAmount: is_numeric($row['total_amount'] ?? null) ? (string) $row['total_amount'] : null,
                host: $store['host'] ?? null,
                phone: isset($row['phone']) ? (string) $row['phone'] : null,
                storeKnown: $store !== null,
            );
        }

        return $orders;
    }

    /**
     * @param list<int> $accountIds
     *
     * @return array<int, array{name: string, host: ?string}>
     */
    private function stores(array $accountIds): array
    {
        $rows = (new Query($this->connection))
            ->select(['source_id', 'name', 'host'])
            ->from('order58_stores')
            ->where(['source_id' => $accountIds])
            ->all();

        $stores = [];

        foreach ($rows as $row) {
            if (is_array($row)) {
                $stores[(int) $row['source_id']] = [
                    'name' => (string) $row['name'],
                    'host' => isset($row['host']) && $row['host'] !== '' ? (string) $row['host'] : null,
                ];
            }
        }

        return $stores;
    }
}
