<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\OrderTesting\Application\Comparison\ComparisonScorer;
use App\OrderTesting\Application\Comparison\ScoringPolicy;
use App\OrderTesting\Domain\Comparison\ComparisonStatus;
use App\OrderTesting\Domain\Comparison\FieldComparison;
use App\OrderTesting\Domain\Comparison\OrderComparison;

use function in_array;

/**
 * What a finished training got wrong, as a short list for the trainee — the rows the comparison below already
 * marks, in the same order, and nothing else.
 *
 * It decides nothing: every verdict is read from the comparison and from {@see ComparisonScorer}'s own rules on
 * which rows count (a price, a phone number or a total is shown for reference on the page and is never a mistake).
 * A product on one side only is one finding, as the page and the score treat it.
 */
final class ResultFindings
{
    /**
     * @param bool $unified the unified scoring (v2); the earlier one scored Order details and Order items only
     *
     * @return list<array{kind: 'missed'|'added'|'different', what: string, field: ?string, expected: ?string, entered: ?string}>
     */
    public static function from(OrderComparison $comparison, bool $unified): array
    {
        $found = [];

        foreach ($comparison->items as $item) {
            $verdict = ComparisonScorer::itemVerdict($item);
            $name = $item->original?->productName ?? $item->demo?->productName ?? $item->label();

            if ($verdict === ComparisonStatus::MissingInDemo) {
                $found[] = ['kind' => 'missed', 'what' => $name, 'field' => null, 'expected' => $item->original?->quantityLabel(), 'entered' => null];
            } elseif ($verdict === ComparisonStatus::ExtraInDemo) {
                $found[] = ['kind' => 'added', 'what' => $name, 'field' => null, 'expected' => null, 'entered' => $item->demo?->quantityLabel()];
            } elseif ($verdict === ComparisonStatus::Different) {
                foreach ($item->fields as $field) {
                    // The same facets the verdict above was made of (never the unit price or the Options list).
                    if (isset(ComparisonScorer::V2_FACETS[$field->label]) && !in_array($field->status, [ComparisonStatus::Match, ComparisonStatus::Uncomparable], true)) {
                        $found[] = ['kind' => 'different', 'what' => $name, 'field' => $field->label, 'expected' => $field->original, 'entered' => $field->demo];
                    }
                }
            }
        }

        $header = [];

        foreach ($comparison->sections as $section) {
            // The earlier scoring (v1) counted Order details only, its card details included.
            if ($section->title === ComparisonScorer::ORDER || ($unified && in_array($section->title, [ComparisonScorer::CUSTOMER, ComparisonScorer::ADDRESS], true))) {
                $header = [...$header, ...ComparisonScorer::shownFields($section), ...(!$unified ? $comparison->payment : [])];
            }
        }

        foreach ($header as $field) {
            if (!($unified && isset(ScoringPolicy::REFERENCE_ONLY[$field->label])) && self::counted($field, $unified)) {
                $found[] = ['kind' => 'different', 'what' => $field->label, 'field' => null, 'expected' => $field->original, 'entered' => $field->demo];
            }
        }

        return $found;
    }

    /** A value only the trainee entered is a gap in the original order, except the two the unified score counts. */
    private static function counted(FieldComparison $field, bool $unified): bool
    {
        return match ($field->status) {
            ComparisonStatus::Different, ComparisonStatus::MissingInDemo => true,
            ComparisonStatus::ExtraInDemo => $unified && ComparisonScorer::unifiedExtraCounts($field),
            default => false,
        };
    }
}
