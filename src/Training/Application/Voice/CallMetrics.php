<?php

declare(strict_types=1);

namespace App\Training\Application\Voice;

use function array_slice;
use function is_array;
use function is_numeric;
use function is_string;
use function mb_substr;
use function preg_match;
use function round;

/**
 * One call's measurements as the browser sent them with call-done, reduced to known fields and plain numbers
 * before they are stored (in `state_json.metrics`, keyed by call number — no extra write).
 *
 * The same definitions for every provider, measured in the browser from the REAL audio levels:
 *  - `connectMs`: from asking this server to connect until the call is open (token/offer + provider setup);
 *  - `latencyMs`: per answered turn, from the last moment the employee's microphone carried speech to the
 *    first moment the customer's voice was audible — what the trainee waits through;
 *  - counts of turns, interruptions (the customer's audio cut by the employee), tool calls, transcript lines;
 *  - `usage`: token counts the provider itself reported (measured, not estimated).
 * The provider and model are recorded by the SERVER from the attempt, never taken from the browser.
 */
final class CallMetrics
{
    private const COUNTS = ['turns', 'interruptions', 'toolCalls', 'toolFailures', 'agentLines', 'customerLines', 'emptyTranscripts', 'goAway', 'reconnects'];
    private const USAGE = ['inputTokens', 'outputTokens', 'inputAudioTokens', 'outputAudioTokens', 'inputTextTokens', 'outputTextTokens', 'cachedTokens', 'thoughtsTokens', 'totalTokens', 'reports'];

    /**
     * @param mixed $raw the decoded `metrics` field
     *
     * @return array<string, mixed>|null
     */
    public static function sanitize(mixed $raw, string $provider, ?string $model): ?array
    {
        if (!is_array($raw)) {
            return null;
        }

        $out = ['provider' => $provider, 'model' => $model];
        $out['connectMs'] = self::number($raw['connectMs'] ?? null, 0, 120000);

        $latencies = [];
        $givenLatencies = $raw['latencyMs'] ?? null;
        /** @var array<array-key, mixed> $latencyList */
        $latencyList = is_array($givenLatencies) ? $givenLatencies : [];
        foreach (array_slice($latencyList, 0, 300) as $value) {
            $n = self::number($value, 0, 60000);
            if ($n !== null) {
                $latencies[] = $n;
            }
        }
        $out['latencyMs'] = $latencies;

        foreach (self::COUNTS as $key) {
            $out[$key] = (int) (self::number($raw[$key] ?? null, 0, 100000) ?? 0);
        }

        $usage = [];
        $givenUsage = $raw['usage'] ?? null;
        /** @var array<array-key, mixed> $given */
        $given = is_array($givenUsage) ? $givenUsage : [];
        foreach (self::USAGE as $key) {
            $n = self::number($given[$key] ?? null, 0, 100000000);
            if ($n !== null) {
                $usage[$key] = (int) $n;
            }
        }
        $out['usage'] = $usage;
        $scope = $raw['usageScope'] ?? null;
        $out['usageScope'] = is_string($scope) && preg_match('/^[a-z_]{1,32}$/', $scope) === 1 ? $scope : null;
        $out['closeCode'] = self::number($raw['closeCode'] ?? null, 0, 9999);
        $error = $raw['error'] ?? null;
        $out['error'] = is_string($error) ? mb_substr($error, 0, 160) : null;

        return $out;
    }

    /**
     * The latency summary shown on the result page: count, median, p95 and mean in ms (nearest-rank p95).
     *
     * @param list<int|float> $values
     *
     * @return array{n: int, median: ?int, p95: ?int, mean: ?int}
     */
    public static function summary(array $values): array
    {
        $n = count($values);
        if ($n === 0) {
            return ['n' => 0, 'median' => null, 'p95' => null, 'mean' => null];
        }
        sort($values);
        $half = intdiv($n, 2);
        $median = $n % 2 === 1 ? $values[$half] : ($values[$half - 1] + $values[$half]) / 2;
        $p95 = $values[max(0, (int) ceil(0.95 * $n) - 1)];

        return ['n' => $n, 'median' => (int) round($median), 'p95' => (int) round($p95), 'mean' => (int) round(array_sum($values) / $n)];
    }

    private static function number(mixed $value, int|float $min, int|float $max): int|float|null
    {
        if (!is_numeric($value)) {
            return null;
        }
        $n = $value + 0;

        return $n < $min || $n > $max ? null : (is_float($n) ? round($n, 1) : $n);
    }
}
