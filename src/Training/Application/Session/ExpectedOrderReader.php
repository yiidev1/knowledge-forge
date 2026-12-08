<?php

declare(strict_types=1);

namespace App\Training\Application\Session;

use App\OrderTesting\Application\Comparison\OrderNormalizer;
use App\Training\Domain\OrderSource;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

use function array_filter;
use function array_slice;
use function implode;
use function fmod;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function mb_substr;
use function preg_replace;
use function str_contains;
use function strlen;
use function strtolower;
use function substr;
use function trim;

/**
 * The expected order of a training attempt, read once from the stored order and kept with the attempt.
 *
 * Two parts, both server-side only:
 *  - **expected** — the order document and its canonical item lines, exactly the shapes the existing
 *    comparison reads (`payload_json`, `comparison_json`), so Original and Case Orders are scored by the
 *    same engine Manage Orders uses;
 *  - **scenario** (version 2) — what the AI customer may say, taken ONLY from that original order, read
 *    through the same {@see OrderNormalizer} the comparison uses so the conversation and the scoring see
 *    the same values: pickup or delivery, the customer's name and phone, the delivery address, the payment
 *    METHOD (never card digits — the stored order holds none beyond a last four, which is not passed on),
 *    the order note, and every item with its choices kept with that item. A field the order does not have
 *    is null and stays null: the customer is told it does not have it, never to make one up. No prices,
 *    no ids.
 *
 * Earlier attempts keep the scenario they were created with (version 1: an invented name, phone and
 * street, items handed out one at a time by a tool); the voice session still understands it.
 */
final readonly class ExpectedOrderReader
{
    public function __construct(
        private ConnectionInterface $connection,
        private OrderNormalizer $normalizer = new OrderNormalizer(),
    ) {}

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
        $normalized = $this->normalizer->fromJson((string) $order['payload_json']);

        $spoken = [];

        foreach ($lines as $item) {
            $spoken[] = self::describe($item);
        }

        $address = null;

        if ($delivery && $normalized !== null) {
            $a = $normalized->address;
            // The destination line is the full address the customer gave (the street line itself is
            // redacted from stored orders); without it, the parts that are there, and nothing invented.
            $line = self::clean($a->destination);
            $line = $line === null ? null : (string) preg_replace('/,\s*(USA|United States)$/i', '', $line);

            if ($line === null) {
                $parts = array_filter([self::clean($a->street), self::clean($a->city), trim((self::clean($a->state) ?? '') . ' ' . (self::clean($a->postalCode) ?? ''))], static fn($v) => $v !== null && $v !== '');
                $line = $parts === [] ? null : implode(', ', $parts);
            }

            $address = $line === null ? null : ['line' => $line, 'unit' => self::clean($a->street2)];
        }

        return [
            'expected' => [
                'source' => $source->value,
                'payload' => (string) $order['payload_json'],
                'items' => $lines,
                'itemsSyncedAt' => isset($order['items_synced_at']) ? (string) $order['items_synced_at'] : null,
            ],
            'scenario' => [
                'version' => 2,
                'orderType' => $delivery ? 'delivery' : 'pickup',
                'name' => self::clean($normalized?->customer->displayName()),
                'phone' => self::phone($normalized?->customer->phone),
                'address' => $address,
                'payment' => self::payment($normalized?->paymentMethod),
                'note' => self::clean($normalized?->customer->instructions),
                'items' => $spoken,
            ],
        ];
    }

    private static function clean(?string $value): ?string
    {
        $value = $value === null ? '' : trim(self::withoutCardData($value));

        return $value === '' ? null : mb_substr($value, 0, 200);
    }

    /**
     * Card data never reaches the AI provider — not even when someone typed it into a free-text field
     * (an order note, an item instruction): card-like numbers (13–19 digits), security codes and expiry
     * dates are removed. The stored order is untouched; this is only what the customer is told.
     */
    private static function withoutCardData(string $text): string
    {
        $text = (string) preg_replace('/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/', '[removed]', $text);
        $text = (string) preg_replace('/\b(?:cvv2?|cvc2?|cid|csc|security\s*code|sec\s*code)\b\s*[:#=-]?\s*\d{3,4}\b/i', '[removed]', $text);

        return (string) preg_replace('/\b(?:exp(?:iry|iration|\.)?(?:\s*date)?|valid\s*thru)\s*[:#=-]?\s*(?:0?[1-9]|1[0-2])\s*[\/-]\s*(?:\d{4}|\d{2})\b/i', '[removed]', $text);
    }

    /** Ten digits as people say them (516-555-0142); anything else as stored; null when there is none. */
    private static function phone(?string $value): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $value);

        if ($digits === '') {
            return null;
        }

        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }

        return strlen($digits) === 10 ? substr($digits, 0, 3) . '-' . substr($digits, 3, 3) . '-' . substr($digits, 6) : self::clean($value);
    }

    /** The payment METHOD only: cash, credit card, or the stored wording; null when the order has none. */
    private static function payment(?string $value): ?string
    {
        $method = strtolower(trim((string) $value));

        if ($method === '') {
            return null;
        }

        if (str_contains($method, 'cash')) {
            return 'cash';
        }

        if (str_contains($method, 'card') || str_contains($method, 'credit') || str_contains($method, 'debit')) {
            return 'credit card';
        }

        return self::clean((string) preg_replace('/[^a-z ]+/', ' ', $method));
    }

    /**
     * One item as the customer knows it: what it is, how many, and its details (size or style
     * choices, sides, sauces, extras, special instructions) as separate facts — so the customer can
     * ask for the item first and give each detail when the employee asks, like a person would.
     *
     * @param array<array-key, mixed> $item a canonical item (`comparison_json`)
     *
     * @return array{qty: int|float, name: string, details: list<string>}
     */
    private static function describe(array $item): array
    {
        $qty = (float) trim((string) ($item['qty'] ?? '1'));
        $qty = $qty <= 0 ? 1 : (fmod($qty, 1.0) === 0.0 ? (int) $qty : $qty);
        $details = [];

        foreach ((array) ($item['combinations'] ?? []) as $c) {
            if (is_array($c) && isset($c['optionName']) && trim((string) $c['optionName']) !== '') {
                $details[] = self::withoutCardData(trim((string) ($c['attributeName'] ?? 'Choice')) . ': ' . trim((string) $c['optionName']));
            }
        }

        foreach ((array) ($item['additionals'] ?? []) as $a) {
            if (!is_array($a) || !isset($a['optionName']) || trim((string) $a['optionName']) === '') {
                continue;
            }

            $count = (float) ($a['qty'] ?? 1);
            $option = ($count > 1 ? (string) (fmod($count, 1.0) === 0.0 ? (int) $count : $count) . ' × ' : '') . trim((string) $a['optionName']);
            $group = trim((string) ($a['name'] ?? ''));
            $fact = self::withoutCardData($group !== '' ? $group . ': ' . $option : $option);

            if (!in_array($fact, $details, true)) {
                $details[] = $fact;
            }
        }

        $note = trim(self::withoutCardData((string) ($item['instructions'] ?? '')));

        if ($note !== '') {
            $details[] = 'Special instruction: ' . $note;
        }

        return [
            'qty' => $qty,
            'name' => trim(self::withoutCardData((string) ($item['productName'] ?? $item['displayName'] ?? 'item'))),
            'details' => array_slice($details, 0, 20),
        ];
    }
}
