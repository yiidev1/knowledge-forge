<?php

declare(strict_types=1);

namespace App\TrainingReports\Infrastructure;

use function is_numeric;
use function is_scalar;
use function round;

/**
 * Typed reads of a database row (PDO returns strings and nulls): the reports never let a missing value turn into 0.
 */
final class Row
{
    /** @param array<array-key, mixed> $row */
    public static function int(array $row, string $key): int
    {
        $value = $row[$key] ?? null;

        return is_numeric($value) ? (int) $value : 0;
    }

    /** @param array<array-key, mixed> $row */
    public static function intOrNull(array $row, string $key): ?int
    {
        $value = $row[$key] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }

    /** @param array<array-key, mixed> $row */
    public static function floatOrNull(array $row, string $key, int $precision = 2): ?float
    {
        $value = $row[$key] ?? null;

        return is_numeric($value) ? round((float) $value, $precision) : null;
    }

    /** @param array<array-key, mixed> $row */
    public static function string(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    /** @param array<array-key, mixed> $row */
    public static function stringOrNull(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
