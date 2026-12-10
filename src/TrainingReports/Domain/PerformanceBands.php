<?php

declare(strict_types=1);

namespace App\TrainingReports\Domain;

use function array_map;
use function count;
use function explode;
use function is_numeric;
use function trim;

/**
 * The performance bands of AI Training Reports (owner's decision, 2026-12-10) and the sample size they need: at least
 * 5 completed, scored attempts. There was no pass/fail rule, exam or band in the system before, and none is added.
 *
 * - Excellent: average ≥ 95 %; Good: ≥ 85 %; Needs Improvement: ≥ 70 %; Requires Training: below 70 %.
 * - The average is the person's average Overall Match Score over their completed, scored attempts (the stored
 *   `score`, never recalculated) in the selected period and filters.
 * - Fewer completed, scored attempts than {@see self::$minCompleted}: "Insufficient data" — no band. No completed
 *   attempt at all: "No completed training". So one lucky (or unlucky) attempt never ranks a person.
 *
 * Presentation only: nothing is stored, no score changes, nobody is approved or failed by it. Configured with
 * `AI_TRAINING_REPORT_BANDS` (e.g. `95,85,70`) and `AI_TRAINING_REPORT_MIN_COMPLETED`.
 */
final readonly class PerformanceBands
{
    public const DEFAULT_BANDS = '95,85,70';
    public const DEFAULT_MIN_COMPLETED = 5;

    public function __construct(
        public float $excellent = 95.0,
        public float $good = 85.0,
        public float $needsImprovement = 70.0,
        public int $minCompleted = self::DEFAULT_MIN_COMPLETED,
    ) {}

    /** From the configured text; anything unusable (not three descending percentages) falls back to the defaults. */
    public static function fromConfig(string $bands, int $minCompleted): self
    {
        $parts = array_map(trim(...), explode(',', $bands));
        $min = max(1, $minCompleted);

        if (count($parts) !== 3 || !is_numeric($parts[0]) || !is_numeric($parts[1]) || !is_numeric($parts[2])) {
            return new self(minCompleted: $min);
        }

        [$excellent, $good, $needs] = [(float) $parts[0], (float) $parts[1], (float) $parts[2]];

        if (!($excellent <= 100.0 && $excellent > $good && $good > $needs && $needs > 0.0)) {
            return new self(minCompleted: $min);
        }

        return new self($excellent, $good, $needs, $min);
    }

    /**
     * @param ?float $average     the average stored score of the completed, scored attempts (null: none)
     * @param int    $scoredCount how many completed attempts have a score
     */
    public function classify(?float $average, int $scoredCount): PerformanceBand
    {
        if ($average === null || $scoredCount === 0) {
            return PerformanceBand::NoTraining;
        }

        if ($scoredCount < $this->minCompleted) {
            return PerformanceBand::InsufficientData;
        }

        return match (true) {
            $average >= $this->excellent => PerformanceBand::Excellent,
            $average >= $this->good => PerformanceBand::Good,
            $average >= $this->needsImprovement => PerformanceBand::NeedsImprovement,
            default => PerformanceBand::RequiresTraining,
        };
    }

    /** The bands in words, for the page's explanation. */
    public function describe(): string
    {
        return sprintf(
            'Performance: Excellent %s%%+, Good %s%%+, Needs Improvement %s%%+, Requires Training below %s%% — the average score, shown once someone has %d or more completed attempts.',
            self::number($this->excellent),
            self::number($this->good),
            self::number($this->needsImprovement),
            self::number($this->needsImprovement),
            $this->minCompleted,
        );
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }
}
