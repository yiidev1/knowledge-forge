<?php

declare(strict_types=1);

namespace App\TrainingReports\Web;

use App\Shared\Application\Time\AppTimeZone;
use App\TrainingReports\Domain\MistakeCategory;
use App\TrainingReports\Domain\PerformanceBand;
use App\TrainingReports\Domain\PersonKey;
use Generator;

use function array_map;
use function implode;
use function is_float;
use function is_int;
use function is_string;

/**
 * The columns and rows of each CSV export — the complete filtered data set, in business terms: the figures the pages
 * show (plus highest/lowest/latest for people), no technical metadata (ids, models, prompt versions, latency) and no
 * serious-mistake counts. Times are in the business time zone (named in the column header); amounts as stored; empty =
 * not available. No customer name, phone or address is exported. (The hidden Mistake Analysis and AI Provider
 * Performance keep their own exports for when they are offered again.)
 */
final class ReportExports
{
    public const PEOPLE = [
        'Trainee', 'Username', 'Role', 'Account status', 'Attempts', 'Completed', 'Incomplete', 'Unique orders',
        'Average score %', 'Highest score %', 'Lowest score %', 'Latest score %', 'Change (points)',
        'Average call time (hh:mm:ss)', 'Total call time (hh:mm:ss)', 'Performance', 'Last training (local)',
    ];

    public const STORES = [
        'Store', 'Store ID', 'Trainees', 'Attempts', 'Completed', 'Average score %', 'Average call time (hh:mm:ss)',
        'Total call time (hh:mm:ss)', 'Last training (local)',
    ];

    public const ATTEMPTS = [
        'Training date (local)', 'Trainee', 'Store', 'Original order', 'Practice order', 'Attempt #', 'Order type',
        'Original order total', 'Practice order total', 'Score %', 'Call time (hh:mm:ss)', 'Status', 'Completed (local)',
    ];

    public const MISTAKES = [
        'Order difference', 'On the Serious mistakes list', 'Occurrences', 'Attempts affected', 'Applicable attempts',
        'Share of applicable attempts %', 'Trainees affected', 'Most affected stores', 'Most affected trainees',
    ];

    public const PROVIDERS = [
        'AI provider', 'AI model', 'Prompt version', 'Attempts', 'Trainees', 'Stores', 'Completed', 'Incomplete', 'Cancelled',
        'Completed with a score', 'Average score %', 'Average call time (s)', 'Calls', 'Attempts with serious mistakes %',
        'Delivery share %', 'Average items per order', 'Calls with measurements', 'Latency samples', 'Average latency (ms)',
        'Median latency (ms)', 'P95 latency (ms)', 'Calls with a provider error', 'Reconnects', 'Server go-away notices',
        'Interruptions', 'Tool failures', 'Empty transcripts', 'Average connect time (ms)', 'Reported tokens',
        'Calls with reported token usage', 'Call endings (latest call of each attempt)',
    ];

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return Generator<int, list<string|int|float|null>>
     */
    public static function people(array $rows, AppTimeZone $timeZone): Generator
    {
        foreach ($rows as $r) {
            $band = $r['band'] ?? null;
            yield [
                self::s($r['name'] ?? null), self::s($r['username'] ?? null), self::s($r['role'] ?? null), self::s($r['status'] ?? null),
                self::n($r['attempts'] ?? null), self::n($r['completed'] ?? null), self::i($r['incomplete'] ?? null) + self::i($r['cancelled'] ?? null),
                self::n($r['orders'] ?? null), self::n($r['avgScore'] ?? null), self::n($r['best'] ?? null), self::n($r['worst'] ?? null),
                self::n($r['latestScore'] ?? null), self::n($r['improvement'] ?? null), self::d($r['avgSeconds'] ?? null),
                self::d($r['totalSeconds'] ?? null), $band instanceof PerformanceBand ? $band->label() : null,
                self::time($r['lastAt'] ?? null, $timeZone),
            ];
        }
    }

    /**
     * @param list<array{store: int, name: string, people: int, attempts: int, orders: int, completed: int, incomplete: int, cancelled: int, scored: int, avgScore: ?float, best: ?float, worst: ?float, avgSeconds: ?float, totalSeconds: int, perfect: int, serious: int, withSerious: int, lastAt: ?string}> $rows
     *
     * @return Generator<int, list<string|int|float|null>>
     */
    public static function stores(array $rows, AppTimeZone $timeZone): Generator
    {
        foreach ($rows as $r) {
            yield [
                $r['name'], $r['store'], $r['people'], $r['attempts'], $r['completed'], $r['avgScore'], self::d($r['avgSeconds']),
                self::d($r['totalSeconds']), self::time($r['lastAt'], $timeZone),
            ];
        }
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     *
     * @return Generator<int, list<string|int|float|null>>
     */
    public static function attempts(iterable $rows, AppTimeZone $timeZone): Generator
    {
        foreach ($rows as $r) {
            $status = self::s($r['status'] ?? null) ?? '';
            yield [
                self::time($r['startedAt'] ?? null, $timeZone), self::s($r['personName'] ?? null), self::s($r['storeName'] ?? null),
                self::n($r['order'] ?? null), self::n($r['practiceOrder'] ?? null), self::n($r['attemptNo'] ?? null),
                ReportFormat::orderType(self::s($r['orderType'] ?? null)), self::s($r['orderTotal'] ?? null), self::s($r['practiceTotal'] ?? null),
                $status === 'COMPLETED' ? self::n($r['score'] ?? null) : null, self::d($r['seconds'] ?? null),
                ReportFormat::status($status, self::s($r['callStatus'] ?? null) ?? ''), self::time($r['finishedAt'] ?? null, $timeZone),
            ];
        }
    }

    /**
     * @param array{attempts: int, categories: list<array{category: MistakeCategory, occurrences: int, attempts: int, people: int, applicable: int}>, byStore: array<string, list<array{store: int, name: string, occurrences: int, attempts: int}>>, byPerson: array<string, list<array{key: PersonKey, name: string, occurrences: int, attempts: int}>>, storeTop: array<int, ?MistakeCategory>} $mistakes
     *
     * @return Generator<int, list<string|int|float|null>>
     */
    public static function mistakes(array $mistakes): Generator
    {
        foreach ($mistakes['categories'] as $c) {
            $key = $c['category']->value;
            yield [
                $c['category']->label(),
                $c['category']->isSerious() ? 'Yes' : 'No',
                $c['occurrences'],
                $c['attempts'],
                $c['applicable'],
                $c['applicable'] > 0 ? round($c['attempts'] / $c['applicable'] * 100, 1) : null,
                $c['people'],
                implode('; ', array_map(static fn(array $s): string => $s['name'] . ' (' . $s['occurrences'] . ')', $mistakes['byStore'][$key] ?? [])),
                implode('; ', array_map(static fn(array $p): string => $p['name'] . ' (' . $p['occurrences'] . ')', $mistakes['byPerson'][$key] ?? [])),
            ];
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return Generator<int, list<string|int|float|null>>
     */
    public static function providers(array $rows): Generator
    {
        foreach ($rows as $r) {
            $endings = [];
            $raw = $r['endings'] ?? [];
            if (is_array($raw)) {
                foreach ($raw as $reason => $n) {
                    $endings[] = ReportFormat::ending((string) $reason) . ': ' . (is_int($n) ? $n : 0);
                }
            }
            $completed = self::i($r['completed'] ?? null);
            $withResult = self::i($r['withResult'] ?? null);
            $withSerious = self::i($r['withSerious'] ?? null);
            $attempts = self::i($r['attempts'] ?? null);
            $delivery = self::i($r['delivery'] ?? null);
            yield [
                ReportFormat::provider(self::s($r['provider'] ?? null) ?? ''), self::s($r['model'] ?? null), self::s($r['prompt'] ?? null),
                $attempts, self::n($r['people'] ?? null), self::n($r['stores'] ?? null), $completed, self::n($r['incomplete'] ?? null),
                self::n($r['cancelled'] ?? null), self::n($r['scored'] ?? null), self::n($r['avgScore'] ?? null), self::n($r['avgSeconds'] ?? null),
                self::n($r['calls'] ?? null), $withResult > 0 ? round($withSerious / $withResult * 100, 1) : null,
                $attempts > 0 ? round($delivery / $attempts * 100, 1) : null, self::n($r['avgItems'] ?? null), self::n($r['metricCalls'] ?? null),
                self::n($r['latencyN'] ?? null), self::n($r['latencyAvg'] ?? null), self::n($r['latencyMedian'] ?? null), self::n($r['latencyP95'] ?? null),
                self::n($r['errors'] ?? null), self::n($r['reconnects'] ?? null), self::n($r['goAway'] ?? null), self::n($r['interruptions'] ?? null),
                self::n($r['toolFailures'] ?? null), self::n($r['emptyTranscripts'] ?? null), self::n($r['connectMs'] ?? null), self::n($r['tokens'] ?? null),
                self::n($r['tokenCalls'] ?? null), implode('; ', $endings),
            ];
        }
    }

    private static function i(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }

    private static function s(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** A duration as the pages print it, `HH:MM:SS` (empty when there is none). */
    private static function d(mixed $value): ?string
    {
        return is_int($value) || is_float($value) ? ReportFormat::duration($value) : null;
    }

    private static function n(mixed $value): int|float|null
    {
        return is_int($value) || is_float($value) ? $value : null;
    }

    private static function time(mixed $utc, AppTimeZone $timeZone): ?string
    {
        return is_string($utc) && $utc !== '' ? ReportFormat::when($utc, $timeZone, 'Y-m-d H:i') : null;
    }
}
