<?php

declare(strict_types=1);

namespace App\TrainingReports\Web;

use App\OrderTesting\Web\MoneyDisplay;
use App\Shared\Application\Time\AppTimeZone;
use DateTimeImmutable;
use DateTimeZone;

use function intdiv;
use function number_format;
use function round;
use function rtrim;
use function sprintf;

/**
 * How the reports print their figures. A value that does not exist prints "N/A" (or a dash in a table cell) —
 * never 0: no score is not a zero score, and a rate over nothing is not 0 %.
 */
final class ReportFormat
{
    public const NA = 'N/A';

    public static function score(?float $value): string
    {
        return $value === null ? self::NA : self::trim($value, 1) . '%';
    }

    /** Part of a whole as a percentage, or N/A when the whole is 0. */
    public static function rate(int $part, int $whole): string
    {
        return $whole <= 0 ? self::NA : self::trim($part / $whole * 100, 1) . '%';
    }

    /**
     * A call time or a total of call time, exactly, as `HH:MM:SS` (e.g. `00:24:55`, `01:02:03`; more hour digits past
     * 99 hours). Every duration in the reports — cards, tables, charts and exports — is printed this way, so the parts
     * always add up to the whole: nothing is rounded to minutes. An average (a fraction of a second) is rounded to the
     * nearest second.
     */
    public static function duration(int|float|null $seconds): string
    {
        if ($seconds === null) {
            return self::NA;
        }
        $s = max(0, (int) round($seconds));

        return sprintf('%02d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
    }

    public static function money(?string $amount): string
    {
        $shown = MoneyDisplay::amount($amount);

        return $shown === null ? '—' : '$' . $shown;
    }

    public static function ms(?float $value): string
    {
        return $value === null ? self::NA : self::trim($value / 1000, 2) . ' s';
    }

    public static function number(int|float $value): string
    {
        return is_int($value) ? number_format($value) : self::trim($value, 1);
    }

    /** "+12" / "−3" / "0" — a change in points or counts. */
    public static function delta(?float $value, string $suffix = ''): string
    {
        if ($value === null) {
            return self::NA;
        }
        $rounded = round($value, 1);

        return ($rounded > 0 ? '+' : ($rounded < 0 ? '−' : '')) . self::trim(abs($rounded), 1) . $suffix;
    }

    /** A local calendar date (`Y-m-d`) in words. */
    public static function day(string $ymd): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);

        return $date === false ? $ymd : $date->format('M j, Y');
    }

    /** A stored UTC timestamp in the business time zone. */
    public static function when(?string $utc, AppTimeZone $timeZone, string $format = 'M j, Y g:i A'): string
    {
        if ($utc === null || $utc === '') {
            return '—';
        }

        return $timeZone->format(new DateTimeImmutable($utc, new DateTimeZone('UTC')), $format);
    }

    public static function provider(string $id): string
    {
        return match ($id) {
            'openai' => 'OpenAI',
            'gemini' => 'Google Gemini',
            '' => 'Not recorded',
            default => $id,
        };
    }

    public static function orderType(?string $type): string
    {
        return match ($type) {
            'pickup' => 'Pickup',
            'delivery' => 'Delivery',
            default => '—',
        };
    }

    public static function source(string $source): string
    {
        return match ($source) {
            'original' => 'Original order',
            'case' => 'Case order',
            default => $source,
        };
    }

    /** The attempt's status as the training pages say it. */
    public static function status(string $status, string $callStatus): string
    {
        return match ($status) {
            'COMPLETED' => 'Completed',
            'CANCELLED' => 'Cancelled',
            default => $callStatus === 'IN_CALL' ? 'In call' : 'Incomplete',
        };
    }

    public static function statusBadge(string $status): string
    {
        return match ($status) {
            'COMPLETED' => 'success',
            'CANCELLED' => 'muted',
            default => 'warning',
        };
    }

    /** How a call ended, in words (the attempt's latest call). */
    public static function ending(?string $reason): string
    {
        return match ($reason) {
            null, '' => '—',
            'order_submitted' => 'Order submitted',
            'order_complete' => 'Customer ended the call',
            'employee_asked' => 'Employee ended the call',
            'manual' => 'Hung up from the panel',
            'silence' => 'No answer (silence)',
            'time_limit' => 'Time limit reached',
            'disconnected' => 'Connection lost',
            'error' => 'Provider or connection error',
            'cancelled' => 'Training cancelled',
            'panel_closed' => 'Panel closed',
            'ended' => 'Ended',
            default => $reason,
        };
    }

    private static function trim(float $value, int $decimals): string
    {
        return rtrim(rtrim(number_format($value, $decimals), '0'), '.');
    }
}
