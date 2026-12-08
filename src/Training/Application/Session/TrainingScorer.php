<?php

declare(strict_types=1);

namespace App\Training\Application\Session;

use App\OrderTesting\Application\Comparison\ComparisonScorer;
use App\OrderTesting\Application\Comparison\DemoOrderNormalizer;
use App\OrderTesting\Application\Comparison\OrderComparator;
use App\OrderTesting\Application\Comparison\OrderNormalizer;
use App\OrderTesting\Application\Comparison\ScoringPolicies;
use App\OrderTesting\Application\Comparison\ScoringPolicy;
use App\OrderTesting\Domain\Comparison\ComparisonScore;
use App\OrderTesting\Domain\Comparison\ItemAvailability;
use App\OrderTesting\Domain\Comparison\NormalizedItem;
use App\OrderTesting\Domain\Comparison\OrderComparison;
use App\OrderTesting\Domain\Comparison\OriginalItems;
use App\OrderTesting\Domain\DemoOrder;
use App\Shared\Order58\Items\CanonicalItem;
use App\Training\Domain\TrainingAttempt;

use function is_array;
use function is_numeric;
use function round;

/**
 * Scores a training attempt with the EXISTING comparison engine — the one Manage Orders and Practice
 * Orders use — against the expected order stored with the attempt (so a later sync never changes it).
 *
 * The same normalizers read both sides; only the source differs: the attempt's own snapshot of the
 * Original or Case Order instead of `order_orders`. The training score counts the sections the trainee
 * controls — the items and the order details (pickup or delivery) — and not the customer name, phone or
 * address, which the AI customer makes up.
 */
final readonly class TrainingScorer
{
    /** The existing engine's relative weights, for the sections a trainee is judged on. */
    private const SCORED = [ComparisonScorer::ITEMS => 90.0, ComparisonScorer::ORDER => 40.0];

    public function __construct(
        private OrderNormalizer $orderNormalizer,
        private DemoOrderNormalizer $demoNormalizer,
        private OrderComparator $comparator,
        private ComparisonScorer $scorer,
        private ScoringPolicies $policies = new ScoringPolicies(),
    ) {}

    /**
     * The policy for this attempt: the one its saved result names (a result never changes), otherwise the
     * one that applies to the submitted order — the same answer Manage Orders and Practice Orders get for it.
     */
    public function policyFor(TrainingAttempt $attempt, DemoOrder $demo): ScoringPolicy
    {
        $saved = $attempt->result['version'] ?? null;

        if ($attempt->status === 'COMPLETED') {
            return ScoringPolicy::forVersion(is_numeric($saved) ? (int) $saved : ScoringPolicy::V1);
        }

        return $this->policies->forDemo($demo);
    }

    public function comparison(TrainingAttempt $attempt, DemoOrder $demo, ?ScoringPolicy $policy = null): OrderComparison
    {
        $policy ??= $this->policyFor($attempt, $demo);
        $items = [];

        foreach ((array) ($attempt->expected['items'] ?? []) as $stored) {
            if (is_array($stored)) {
                $items[] = NormalizedItem::fromCanonical(CanonicalItem::fromArray($stored));
            }
        }

        $original = OriginalItems::of(
            ItemAvailability::of('SYNCED', true),
            $items,
            isset($attempt->expected['itemsSyncedAt']) ? (string) $attempt->expected['itemsSyncedAt'] : null,
        );

        return $this->comparator->compare(
            $this->orderNormalizer->fromJson((string) ($attempt->expected['payload'] ?? '{}')),
            $this->demoNormalizer->normalize($demo),
            $original,
            $policy,
        );
    }

    /**
     * The training score.
     *
     * Version 2 (the unified policy): exactly the score Manage Orders and Practice Orders give the same
     * submitted order — all four sections, {@see ScoringPolicy}. Version 1 (results before it went live): the
     * earlier training formula, Items 90 and Order details 40 of the shared engine's sections.
     *
     * @return array{score: ?float, full: ComparisonScore, version: int}
     */
    public function score(OrderComparison $comparison, ?ScoringPolicy $policy = null): array
    {
        $policy ??= ScoringPolicy::v1();

        if ($policy->isUnified()) {
            $full = $this->scorer->score($comparison, $policy);

            // The whole percentage every page shows for this order (Manage Orders, Practice Orders, here) —
            // the same rounding everywhere; the exact value is kept in the saved breakdown.
            return ['score' => $full->overall === null ? null : (float) $full->displayPercent(), 'full' => $full, 'version' => ScoringPolicy::V2];
        }

        $full = $this->scorer->score($comparison);
        $sum = 0.0;
        $weights = 0.0;

        foreach (self::SCORED as $title => $weight) {
            $section = $full->section($title);

            if ($section !== null && $section->percent !== null) {
                $sum += $section->percent * $weight;
                $weights += $weight;
            }
        }

        return ['score' => $weights > 0 ? round($sum / $weights, 1) : null, 'full' => $full, 'version' => ScoringPolicy::V1];
    }

    /**
     * What a new result saves next to its score: the policy version, each section's percent, its share of
     * the overall, its counts and the critical mistakes — so the result can always be explained as it was.
     *
     * @param array{score: ?float, full: ComparisonScore, version: int} $scored
     *
     * @return array<string, mixed>
     */
    public static function breakdown(array $scored): array
    {
        $sections = [];

        foreach ($scored['full']->sections as $section) {
            if ($section->informationalOnly) {
                continue;
            }

            $sections[] = [
                'title' => $section->title,
                'percent' => $section->percent === null ? null : round($section->percent, 2),
                'share' => round($section->weight, 2),
                'matched' => $section->matched,
                'different' => $section->different,
                'missing' => $section->missing,
                'extra' => $section->extra,
                'scored' => $section->scoredUnits,
            ];
        }

        return [
            'version' => $scored['version'],
            'overall' => $scored['full']->overall === null ? null : round($scored['full']->overall, 2),
            'training' => $scored['score'],
            'sections' => $sections,
            'critical' => $scored['full']->criticalErrors,
        ];
    }
}
