<?php

declare(strict_types=1);

namespace App\Training\Domain;

use DateTimeImmutable;
use DateTimeZone;

use function preg_match;
use function sprintf;

/**
 * The dates one Original Order request may name: both ends inclusive, at most `$maxDates` of them.
 *
 * Counted in calendar dates, never seconds — a day is not always 86,400 seconds — and both ends count, so
 * the same date at both ends is one date. Verified against the live API on 2026-12-04: a 7-date range is
 * answered and an 8-date range is refused (HTTP 400), so the configured default is 7. The end may not be
 * after today: the provider has nothing there yet, and a future range is a typo.
 *
 * The one implementation of the rule. The modal reads `$maxDates` from the page to restrict its pickers,
 * but what may be sent is decided only here.
 */
final readonly class SyncDateRange
{
    private function __construct(
        public string $from,
        public string $to,
    ) {}

    /**
     * @return array{0: self|null, 1: string|null} the range, or null and the reason it was refused
     */
    public static function create(string $from, string $to, int $maxDates, DateTimeImmutable $today): array
    {
        $start = self::parse($from);

        if ($start === null) {
            return [null, 'Start date is required and must be a real date (YYYY-MM-DD).'];
        }

        $end = self::parse($to);

        if ($end === null) {
            return [null, 'End date is required and must be a real date (YYYY-MM-DD).'];
        }

        if ($end < $start) {
            return [null, 'End date cannot be before the start date.'];
        }

        if ($end->format('Y-m-d') > $today->format('Y-m-d')) {
            return [null, 'End date cannot be in the future.'];
        }

        $dates = (int) $start->diff($end)->days + 1;

        if ($dates > $maxDates) {
            return [null, sprintf(
                'Choose at most %d calendar dates (both ends count). This range covers %d.',
                $maxDates,
                $dates,
            )];
        }

        return [new self($start->format('Y-m-d'), $end->format('Y-m-d')), null];
    }

    public function label(): string
    {
        return $this->from === $this->to ? $this->from : $this->from . ' to ' . $this->to;
    }

    /** Exactly `YYYY-MM-DD` and a real date: `2026-02-31` is refused rather than rolled into March. */
    private static function parse(string $value): ?DateTimeImmutable
    {
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
