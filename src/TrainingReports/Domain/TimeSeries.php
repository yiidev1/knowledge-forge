<?php

declare(strict_types=1);

namespace App\TrainingReports\Domain;

use App\Reports\Domain\ReportDateRange;
use App\Shared\Application\Time\AppTimeZone;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The trend charts' buckets: the reader's UTC-hour totals put into LOCAL days, weeks (Monday first) or months of the
 * business time zone — every bucket of the period present, an empty one with no attempts and no averages (never 0 %).
 *
 * The size follows the period: up to 45 days daily, up to 200 days weekly, longer monthly.
 */
final class TimeSeries
{
    /**
     * @param list<array{hour: string, attempts: int, completed: int, scoreSum: float, scored: int, seconds: int, timed: int, serious: int}> $hourly
     *
     * @return array{unit: 'day'|'week'|'month', buckets: list<array{label: string, title: string, attempts: int, completed: int, avgScore: ?float, avgSeconds: ?float, serious: int}>}
     */
    public static function bucket(array $hourly, ReportDateRange $range, AppTimeZone $timeZone): array
    {
        $days = $range->days();
        $unit = $days <= 45 ? 'day' : ($days <= 200 ? 'week' : 'month');
        $zone = $timeZone->zone();
        $utc = new DateTimeZone('UTC');

        // Every bucket of the period, in order, so a quiet day is a visible gap rather than a missing one.
        $buckets = [];
        $cursor = new DateTimeImmutable($range->from . ' 12:00:00', $zone);
        $last = new DateTimeImmutable($range->to . ' 12:00:00', $zone);
        while ($cursor <= $last) {
            $key = self::key($cursor, $unit);
            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'label' => self::label($cursor, $unit),
                    'title' => self::title($cursor, $unit),
                    'attempts' => 0, 'completed' => 0, 'scoreSum' => 0.0, 'scored' => 0, 'seconds' => 0, 'timed' => 0, 'serious' => 0,
                ];
            }
            $cursor = $cursor->modify('+1 day');
        }

        foreach ($hourly as $row) {
            $local = (new DateTimeImmutable($row['hour'], $utc))->setTimezone($zone);
            $key = self::key($local, $unit);
            if (!isset($buckets[$key])) {
                continue;
            }
            $buckets[$key]['attempts'] += $row['attempts'];
            $buckets[$key]['completed'] += $row['completed'];
            $buckets[$key]['scoreSum'] += $row['scoreSum'];
            $buckets[$key]['scored'] += $row['scored'];
            $buckets[$key]['seconds'] += $row['seconds'];
            $buckets[$key]['timed'] += $row['timed'];
            $buckets[$key]['serious'] += $row['serious'];
        }

        $out = [];
        foreach ($buckets as $b) {
            $out[] = [
                'label' => $b['label'],
                'title' => $b['title'],
                'attempts' => $b['attempts'],
                'completed' => $b['completed'],
                'avgScore' => $b['scored'] > 0 ? round($b['scoreSum'] / $b['scored'], 1) : null,
                'avgSeconds' => $b['timed'] > 0 ? round($b['seconds'] / $b['timed'], 1) : null,
                'serious' => $b['serious'],
            ];
        }

        return ['unit' => $unit, 'buckets' => $out];
    }

    private static function key(DateTimeImmutable $local, string $unit): string
    {
        return match ($unit) {
            'day' => $local->format('Y-m-d'),
            'week' => $local->modify('monday this week')->format('Y-m-d'),
            default => $local->format('Y-m'),
        };
    }

    private static function label(DateTimeImmutable $local, string $unit): string
    {
        return match ($unit) {
            'day' => $local->format('M j'),
            'week' => $local->modify('monday this week')->format('M j'),
            default => $local->format('M Y'),
        };
    }

    private static function title(DateTimeImmutable $local, string $unit): string
    {
        return match ($unit) {
            'day' => $local->format('D, M j, Y'),
            'week' => 'Week of ' . $local->modify('monday this week')->format('M j, Y'),
            default => $local->format('F Y'),
        };
    }
}
