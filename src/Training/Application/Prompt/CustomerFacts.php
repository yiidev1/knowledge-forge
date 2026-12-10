<?php

declare(strict_types=1);

namespace App\Training\Application\Prompt;

use function array_filter;
use function array_map;
use function array_values;
use function implode;
use function is_array;
use function is_scalar;
use function is_string;
use function preg_replace;
use function str_ends_with;
use function trim;

/**
 * The AI customer's order, as the delimited ORDER FACTS block both voice providers receive: the DATA of the
 * customer, never its behaviour. Built once from the attempt's version 2 scenario (what
 * {@see \App\Training\Application\Session\ExpectedOrderReader} took from the stored order, nothing invented) and
 * dropped into each provider's own instructions file at `{{ORDER_FACTS}}` ({@see CustomerPrompt}).
 *
 * A fact that is not on the order says so, with the approved way to answer instead of a made-up value (no name,
 * no phone, no address, payment not decided). Those lines depend on the data, so they live here, the same for
 * every provider; how the customer talks lives in the providers' files.
 */
final class CustomerFacts
{
    /** @param array<string, mixed> $scenario a version 2 scenario */
    public static function block(array $scenario): string
    {
        $type = self::orderType($scenario);
        $text = static fn(mixed $v): ?string => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $name = $text($scenario['name'] ?? null);
        $phone = $text($scenario['phone'] ?? null);
        $payment = $text($scenario['payment'] ?? null);
        $note = $text($scenario['note'] ?? null);
        /** @var array<array-key, mixed> $address */
        $address = is_array($scenario['address'] ?? null) ? $scenario['address'] : [];
        $addressLine = $text($address['line'] ?? null);
        $unit = $text($address['unit'] ?? null);

        $order = [];
        $number = 0;
        foreach ((array) ($scenario['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $qty = $item['qty'] ?? 1;
            $line = (++$number) . '. ' . trim(is_scalar($item['name'] ?? null) ? (string) $item['name'] : 'item') . ' — quantity ' . (is_scalar($qty) ? (string) $qty : '1');
            /** @var list<string> $details */
            $details = array_values(array_filter(array_map(self::withoutPlaceholder(...), array_filter((array) ($item['details'] ?? []), 'is_string')), static fn(string $d): bool => $d !== ''));
            $line .= $details === [] ? ' (no choices)' : "\n   choices for THIS item: " . implode('; ', $details);
            $order[] = $line;
        }

        $facts = [];
        $facts[] = '- Order type: ' . $type . '.';
        $facts[] = $name !== null ? '- Your name: ' . $name . '.' : '- Your name: not on the order. If asked, say the order can go under your phone number; never make up a name.';
        $facts[] = $phone !== null ? '- Your phone number: ' . $phone . '.' : '- Phone: not on the order. If asked, say you would rather not give one; never make one up.';
        if ($type === 'delivery') {
            $facts[] = $addressLine !== null
                ? '- Delivery address: ' . $addressLine . ($unit !== null ? ' (' . $unit . ')' : '') . '.'
                : '- Delivery address: not on the order. If asked, say you will text it to them; never make one up.';
        }
        $facts[] = match (true) {
            $payment === 'cash' => '- Payment method: cash.',
            $payment === 'credit card' => '- Payment method: card. You never say or invent any card number, expiry or security code.',
            $payment !== null => '- Payment method: ' . $payment . '.',
            default => '- Payment method: not decided. If asked, say you will sort it out later; never choose a method.',
        };
        $facts[] = $note !== null ? '- A note for the restaurant: "' . $note . '".' : '- A note for the restaurant: none.';

        return "<<<ORDER FACTS\n" . implode("\n", $facts) . "\nItems:\n" . implode("\n", $order) . "\nORDER FACTS>>>";
    }

    /**
     * A menu option whose value Order58 never filled in ("Default / Change Sauce: Change Sauce to {0}") is said without
     * the empty placeholder ("…: Change Sauce"): live 2026-12-10, one customer said "change the sauce to zero" and the
     * other invented "brown sauce".
     */
    private static function withoutPlaceholder(string $detail): string
    {
        $clean = trim(preg_replace('/\s*(?:\b(?:to|with|for|as)\s*)?\{\d*\}/i', '', $detail) ?? $detail);

        if (str_ends_with($clean, ':')) {
            return ''; // nothing left after its label: no choice at all
        }

        return $clean === trim($detail) ? $clean : $clean . ' (which one is not on your order — never name one)';
    }

    /** @param array<string, mixed> $scenario */
    public static function orderType(array $scenario): string
    {
        return ($scenario['orderType'] ?? 'pickup') === 'delivery' ? 'delivery' : 'pickup';
    }
}
