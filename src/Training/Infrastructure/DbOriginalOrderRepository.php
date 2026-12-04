<?php

declare(strict_types=1);

namespace App\Training\Infrastructure;

use App\Shared\Infrastructure\Db\DbDateTime;
use App\Training\Domain\OrderSnapshot;
use App\Training\Domain\OriginalOrderRepositoryInterface;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

use function array_chunk;
use function array_keys;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function mb_substr;

/**
 * The Original Order tables, written in bulk.
 *
 * A chunk of orders costs a fixed handful of statements whatever its size: one multi-row upsert for the
 * orders, one delete and one multi-row insert for the lines that changed — inside one transaction, so
 * an order and its items are always stored together.
 */
final readonly class DbOriginalOrderRepository implements OriginalOrderRepositoryInterface
{
    private const ORDERS = '{{%ai_training_original_orders}}';
    private const ITEMS = '{{%ai_training_original_order_items}}';

    /** Every column an upsert writes, in VALUES order. */
    private const ORDER_COLUMNS = [
        'account_id', 'source_order_id', 'uid', 'seq', 'type', 'status', 'payment_method', 'reservation_phone',
        'total_amount', 'timezone', 'source_created_at', 'source_updated_at', 'payload_json', 'content_hash',
        'items_status', 'items_count', 'items_response_hash', 'items_synced_at', 'items_error',
        'first_synced_at', 'synced_at', 'created_at', 'updated_at',
    ];

    /** Kept from the first time an order was stored. Everything else follows the provider. */
    private const NEVER_UPDATED = ['account_id', 'source_order_id', 'first_synced_at', 'created_at', 'reservation_phone'];

    private const ITEM_COLUMNS = [
        'store_account_id', 'source_order_id', 'source_item_id', 'name', 'qty', 'desc', 'price', 'cost_price', 'type',
        'account_id', 'user_id', 'order_id', 'data', 'customer_id', 'product_id', 'tag', 'pack_idx', 'flag',
        'print_idx', 'deleted', 'free_qty', 'position', 'comparison_json', 'content_hash', 'created_at', 'updated_at',
    ];

    public function __construct(private ConnectionInterface $connection) {}

    public function statesFor(int $accountId, array $sourceOrderIds): array
    {
        $states = [];

        foreach (array_chunk($sourceOrderIds, 500) as $chunk) {
            $rows = (new Query($this->connection))
                ->select(['source_order_id', 'content_hash', 'items_status', 'items_response_hash', 'items_synced_at', 'source_updated_at'])
                ->from(self::ORDERS)
                ->where(['account_id' => $accountId, 'source_order_id' => $chunk])
                ->all();

            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $states[(int) $row['source_order_id']] = [
                    'hash' => (string) $row['content_hash'],
                    'itemsStatus' => (string) $row['items_status'],
                    'itemsHash' => isset($row['items_response_hash']) ? (string) $row['items_response_hash'] : null,
                    'itemsSyncedAt' => DbDateTime::parseNullable(isset($row['items_synced_at']) ? (string) $row['items_synced_at'] : null),
                    'updatedAt' => is_numeric($row['source_updated_at'] ?? null) ? (int) $row['source_updated_at'] : null,
                ];
            }
        }

        return $states;
    }

    public function save(int $accountId, array $snapshots, DateTimeImmutable $now): void
    {
        if ($snapshots === []) {
            return;
        }

        $ts = DbDateTime::format($now);
        $upserts = [];
        $failedExisting = [];
        $replaced = [];
        $lines = [];

        foreach ($snapshots as $snapshot) {
            if ($snapshot->isComplete()) {
                $upserts[] = $this->orderRow($snapshot, $ts);

                if ($snapshot->itemsChanged || !$snapshot->exists) {
                    $replaced[] = $snapshot->order->sourceOrderId;

                    foreach ($snapshot->items ?? [] as $item) {
                        $lines[] = [
                            $item->storeAccountId, $item->sourceOrderId, $item->sourceItemId, $item->name, $item->qty,
                            $item->desc, $item->price, $item->costPrice, $item->type, $item->accountId, $item->userId,
                            $item->orderId, $item->data, $item->customerId, $item->productId, $item->tag,
                            $item->packIdx, $item->flag, $item->printIdx, $item->deleted, $item->freeQty,
                            $item->position, $item->comparisonJson, $item->contentHash, $ts, $ts,
                        ];
                    }
                }
            } elseif (!$snapshot->exists) {
                // Listed, so the trainer can see it exists, but never Ready: it has no items.
                $upserts[] = $this->orderRow($snapshot, $ts);
            } else {
                $failedExisting[$snapshot->order->sourceOrderId] = (string) $snapshot->error;
            }
        }

        $this->connection->transaction(function (ConnectionInterface $db) use ($accountId, $upserts, $replaced, $lines, $failedExisting, $ts): void {
            if ($upserts !== []) {
                $this->upsertOrders($db, $upserts);
            }

            if ($replaced !== []) {
                $db->createCommand()->delete(self::ITEMS, [
                    'store_account_id' => $accountId,
                    'source_order_id' => $replaced,
                ])->execute();
            }

            foreach (array_chunk($lines, 500) as $rows) {
                $db->createCommand()->insertBatch(self::ITEMS, $rows, self::ITEM_COLUMNS)->execute();
            }

            foreach ($failedExisting as $orderId => $error) {
                // The stored order and items stay exactly as they were; a never-completed one is FAILED.
                $db->createCommand(
                    'UPDATE ' . self::ORDERS . " SET `items_error` = :e, `updated_at` = :t,"
                        . " `items_status` = CASE WHEN `items_status` IN ('SYNCED', 'EMPTY') THEN `items_status` ELSE 'FAILED' END"
                        . ' WHERE `account_id` = :a AND `source_order_id` = :o',
                    [':e' => mb_substr($error, 0, 255), ':t' => $ts, ':a' => $accountId, ':o' => $orderId],
                )->execute();
            }
        });
    }

    /** @return array<string, mixed> one VALUES row, keyed by column */
    private function orderRow(OrderSnapshot $snapshot, string $ts): array
    {
        $order = $snapshot->order;
        $complete = $snapshot->isComplete();

        return [
            'account_id' => $order->accountId,
            'source_order_id' => $order->sourceOrderId,
            'uid' => $order->uid,
            'seq' => $order->seq,
            'type' => $order->type === null ? null : mb_substr($order->type, 0, 32),
            'status' => $order->status === null ? null : mb_substr($order->status, 0, 32),
            'payment_method' => $order->paymentMethod === null ? null : mb_substr($order->paymentMethod, 0, 32),
            'reservation_phone' => $order->reservationPhone,
            'total_amount' => $order->money['total_amount'] ?? null,
            'timezone' => $order->timezone,
            'source_created_at' => $order->sourceTimes['source_created_at'] ?? null,
            'source_updated_at' => $order->sourceTimes['source_updated_at'] ?? null,
            'payload_json' => $order->payloadJson,
            'content_hash' => $order->contentHash,
            'items_status' => $complete ? ($snapshot->items === [] ? 'EMPTY' : 'SYNCED') : 'FAILED',
            'items_count' => $complete ? count($snapshot->items ?? []) : null,
            'items_response_hash' => $snapshot->itemsHash,
            'items_synced_at' => $complete ? $ts : null,
            'items_error' => $snapshot->error === null ? null : mb_substr($snapshot->error, 0, 255),
            'first_synced_at' => $ts,
            'synced_at' => $ts,
            'created_at' => $ts,
            'updated_at' => $ts,
        ];
    }

    /**
     * One `INSERT … ON DUPLICATE KEY UPDATE` per 100 orders: new orders are inserted, known ones updated,
     * by the unique (account_id, source_order_id) key — which is also what makes a duplicate impossible.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function upsertOrders(ConnectionInterface $db, array $rows): void
    {
        $quoted = [];

        foreach (self::ORDER_COLUMNS as $column) {
            $quoted[$column] = '`' . $column . '`';
        }

        $updates = [];

        foreach (self::ORDER_COLUMNS as $column) {
            if (!in_array($column, self::NEVER_UPDATED, true)) {
                $updates[] = $quoted[$column] . ' = `new`.' . $quoted[$column];
            }
        }

        // A phone the provider left out must not blank the one it sent last time — the Practice Order
        // link depends on it.
        $updates[] = '`reservation_phone` = COALESCE(`new`.`reservation_phone`, ' . self::ORDERS . '.`reservation_phone`)';

        foreach (array_chunk($rows, 100) as $chunk) {
            $values = [];
            $params = [];

            foreach ($chunk as $i => $row) {
                $placeholders = [];

                foreach (array_keys($quoted) as $column) {
                    $name = ':r' . $i . '_' . $column;
                    $placeholders[] = $name;
                    $params[$name] = $row[$column];
                }

                $values[] = '(' . implode(', ', $placeholders) . ')';
            }

            $db->createCommand(
                'INSERT INTO ' . self::ORDERS . ' (' . implode(', ', $quoted) . ') VALUES ' . implode(', ', $values)
                    . ' AS `new` ON DUPLICATE KEY UPDATE ' . implode(', ', $updates),
                $params,
            )->execute();
        }
    }
}
