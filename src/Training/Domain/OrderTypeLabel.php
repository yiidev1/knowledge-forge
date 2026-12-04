<?php

declare(strict_types=1);

namespace App\Training\Domain;

use function in_array;
use function is_string;
use function preg_replace;
use function strtolower;
use function trim;
use function ucwords;

/**
 * Order58's order types in plain words, and the filter that matches them.
 *
 * The provider writes `take-out` for what a customer calls Pickup and `delivery` for Delivery (verified
 * on the live list API, 2026-12-04). Other values are shown as they arrive, tidied, and a missing type is
 * "Unknown" — never quietly counted as Pickup.
 */
final class OrderTypeLabel
{
    /** Filter value => the raw provider values it matches. */
    private const FILTERS = [
        'pickup' => ['take-out', 'takeout', 'take out', 'pickup', 'pick-up', 'pick up', 'carry-out', 'carryout'],
        'delivery' => ['delivery'],
        'dine-in' => ['dine-in', 'dinein', 'dine in', 'eat-in'],
    ];

    /** @return array<string, string> filter value => label, for the Order Type select */
    public static function filterOptions(): array
    {
        return ['pickup' => 'Pickup', 'delivery' => 'Delivery', 'dine-in' => 'Dine-in'];
    }

    /** A filter value the select offers, or null for "All Types". */
    public static function filter(mixed $raw): ?string
    {
        return is_string($raw) && isset(self::FILTERS[$raw]) ? $raw : null;
    }

    /** @return list<string> the raw values one filter matches */
    public static function rawValuesFor(string $filter): array
    {
        return self::FILTERS[$filter] ?? [];
    }

    public static function label(?string $raw): string
    {
        $value = strtolower(trim((string) $raw));

        if ($value === '') {
            return 'Unknown';
        }

        foreach (self::FILTERS as $filter => $values) {
            if (in_array($value, $values, true)) {
                return self::filterOptions()[$filter];
            }
        }

        return ucwords((string) preg_replace('/[-_]+/', ' ', $value));
    }
}
