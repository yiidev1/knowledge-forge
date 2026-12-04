<?php

declare(strict_types=1);

namespace App\Training\Application\Session;

use App\OrderTesting\Application\Comparison\ComparisonScorer;
use App\OrderTesting\Application\Comparison\DemoOrderNormalizer;
use App\OrderTesting\Application\Comparison\OrderComparator;
use App\OrderTesting\Application\Comparison\OrderNormalizer;
use App\OrderTesting\Domain\Comparison\ComparisonScore;
use App\OrderTesting\Domain\Comparison\ItemAvailability;
use App\OrderTesting\Domain\Comparison\NormalizedItem;
use App\OrderTesting\Domain\Comparison\OrderComparison;
use App\OrderTesting\Domain\Comparison\OriginalItems;
use App\OrderTesting\Domain\DemoOrder;
use App\Shared\Order58\Items\CanonicalItem;
use App\Training\Domain\TrainingAttempt;

use function is_array;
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
    ) {}

    public function comparison(TrainingAttempt $attempt, DemoOrder $demo): OrderComparison
    {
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
        );
    }

    /** @return array{score: ?float, full: ComparisonScore} */
    public function score(OrderComparison $comparison): array
    {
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

        return ['score' => $weights > 0 ? round($sum / $weights, 1) : null, 'full' => $full];
    }
}
