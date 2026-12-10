<?php

declare(strict_types=1);

namespace App\TrainingReports\Domain;

use App\Reports\Domain\ReportDateRange;
use App\Shared\Application\Time\AppTimeZone;
use DateTimeImmutable;

/**
 * The one-click periods above the From/To fields of AI Training Reports.
 *
 * Like the chat report's presets (`App\Reports\Domain\ReportDatePreset`, whose list this one does not change), a
 * preset is only a pair of local calendar dates sent as the ordinary `from`/`to` parameters, so a preset link and
 * a hand-picked range are the same URL. Computed in the business time zone at local midday (DST-safe).
 */
enum ReportDatePreset: string
{
    case Today = 'today';
    case Yesterday = 'yesterday';
    case Last7 = 'last_7';
    case Last30 = 'last_30';
    case ThisMonth = 'this_month';
    case LastMonth = 'last_month';

    public function label(): string
    {
        return match ($this) {
            self::Today => 'Today',
            self::Yesterday => 'Yesterday',
            self::Last7 => 'Last 7 days',
            self::Last30 => 'Last 30 days',
            self::ThisMonth => 'This month',
            self::LastMonth => 'Last month',
        };
    }

    /** @return array{0: string, 1: string} inclusive local `Y-m-d` from and to */
    public function range(AppTimeZone $timeZone, DateTimeImmutable $now): array
    {
        $today = $now->setTimezone($timeZone->zone())->format('Y-m-d');
        $anchor = new DateTimeImmutable($today . ' 12:00:00', $timeZone->zone());

        return match ($this) {
            self::Today => [$today, $today],
            self::Yesterday => [$anchor->modify('-1 day')->format('Y-m-d'), $anchor->modify('-1 day')->format('Y-m-d')],
            self::Last7 => [$anchor->modify('-6 days')->format('Y-m-d'), $today],
            self::Last30 => [$anchor->modify('-' . (ReportDateRange::DEFAULT_DAYS - 1) . ' days')->format('Y-m-d'), $today],
            self::ThisMonth => [$anchor->modify('first day of this month')->format('Y-m-d'), $today],
            self::LastMonth => [
                $anchor->modify('first day of last month')->format('Y-m-d'),
                $anchor->modify('last day of last month')->format('Y-m-d'),
            ],
        };
    }

    public function matches(ReportDateRange $range, AppTimeZone $timeZone, DateTimeImmutable $now): bool
    {
        [$from, $to] = $this->range($timeZone, $now);

        return $range->from === $from && $range->to === $to;
    }
}
