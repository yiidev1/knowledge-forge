<?php

declare(strict_types=1);

namespace App\Training\Application\Session;

use App\Training\Domain\OrderSource;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

use function array_slice;
use function count;
use function crc32;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function sprintf;
use function strtolower;
use function trim;

/**
 * The expected order of a training attempt, read once from the stored order and kept with the attempt.
 *
 * Two parts, both server-side only:
 *  - **expected** — the order document and its canonical item lines, exactly the shapes the existing
 *    comparison reads (`payload_json`, `comparison_json`), so Original and Case Orders are scored by the
 *    same engine Manage Orders uses;
 *  - **scenario** — what the AI customer may say: pickup or delivery, a made-up name and phone, and one
 *    spoken line per item. No real customer data, no prices, no ids.
 */
final readonly class ExpectedOrderReader
{
    private const NAMES = ['Alex', 'Jordan', 'Sam', 'Taylor', 'Chris', 'Morgan', 'Jamie', 'Casey'];
    private const STREETS = ['Maple Street', 'Oak Avenue', 'Cedar Lane', 'Park Road', 'Elm Street', 'Lake Drive'];

    public function __construct(private ConnectionInterface $connection) {}

    /** @return array{expected: array<string, mixed>, scenario: array<string, mixed>}|null */
    public function read(OrderSource $source, int $accountId, int $sourceOrderId, string $seed): ?array
    {
        [$orders, $items, $itemStore] = $source === OrderSource::Original
            ? ['{{%ai_training_original_orders}}', '{{%ai_training_original_order_items}}', 'store_account_id']
            : ['{{%order58_orders}}', '{{%order58_order_items}}', 'store_account_id'];

        $order = (new Query($this->connection))
            ->select(['payload_json', 'type', 'items_status', 'items_synced_at'])
            ->from($orders)
            ->where(['account_id' => $accountId, 'source_order_id' => $sourceOrderId])
            ->one();

        if (!is_array($order)) {
            return null;
        }

        $lines = [];

        foreach ((new Query($this->connection))
            ->select(['comparison_json'])
            ->from($items)
            ->where([$itemStore => $accountId, 'source_order_id' => $sourceOrderId])
            ->orderBy(['position' => SORT_ASC, 'id' => SORT_ASC])
            ->limit(200)
            ->column() as $json) {
            $item = is_string($json) ? json_decode($json, true) : null;

            if (is_array($item) && ($item['deleted'] ?? false) !== true) {
                $lines[] = $item;
            }
        }

        $type = strtolower(trim((string) ($order['type'] ?? '')));
        $delivery = $type === 'delivery';
        $pick = crc32($seed) & 0x7fffffff;

        $spoken = [];

        foreach ($lines as $item) {
            $spoken[] = self::describe($item);
        }

        return [
            'expected' => [
                'source' => $source->value,
                'payload' => (string) $order['payload_json'],
                'items' => $lines,
                'itemsSyncedAt' => isset($order['items_synced_at']) ? (string) $order['items_synced_at'] : null,
            ],
            'scenario' => [
                'orderType' => $delivery ? 'delivery' : 'pickup',
                'name' => (string) self::NAMES[$pick % 8],
                'phone' => sprintf('555-01%02d', $pick % 100),
                'address' => $delivery ? sprintf('%d %s', 10 + ($pick % 90), (string) self::STREETS[$pick % 6]) : null,
                'items' => $spoken,
            ],
        ];
    }

    /**
     * One item as the customer knows it: what it is, how many, and its details (size or style
     * choices, sides, sauces, extras, special instructions) as separate facts — so the customer can
     * ask for the item first and give each detail when the employee asks, like a person would.
     *
     * @param array<string, mixed> $item a canonical item (`comparison_json`)
     *
     * @return array{qty: int|float, name: string, details: list<string>}
     */
    private static function describe(array $item): array
    {
        $qty = (float) trim((string) ($item['qty'] ?? '1'));
        $qty = $qty <= 0 ? 1 : ($qty == (int) $qty ? (int) $qty : $qty);
        $details = [];

        foreach ((array) ($item['combinations'] ?? []) as $c) {
            if (is_array($c) && isset($c['optionName']) && trim((string) $c['optionName']) !== '') {
                $details[] = trim((string) ($c['attributeName'] ?? 'Choice')) . ': ' . trim((string) $c['optionName']);
            }
        }

        foreach ((array) ($item['additionals'] ?? []) as $a) {
            if (!is_array($a) || !isset($a['optionName']) || trim((string) $a['optionName']) === '') {
                continue;
            }

            $count = (float) ($a['qty'] ?? 1);
            $option = ($count > 1 ? (string) ($count == (int) $count ? (int) $count : $count) . ' × ' : '') . trim((string) $a['optionName']);
            $group = trim((string) ($a['name'] ?? ''));
            $fact = $group !== '' ? $group . ': ' . $option : $option;

            if (!in_array($fact, $details, true)) {
                $details[] = $fact;
            }
        }

        $note = trim((string) ($item['instructions'] ?? ''));

        if ($note !== '') {
            $details[] = 'Special instruction: ' . $note;
        }

        return [
            'qty' => $qty,
            'name' => trim((string) ($item['productName'] ?? $item['displayName'] ?? 'item')),
            'details' => array_slice($details, 0, 12),
        ];
    }
}
