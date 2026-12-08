<?php

declare(strict_types=1);

namespace App\OrderTesting\Web;

use App\OrderTesting\Application\Comparison\ComparisonScorer;
use App\OrderTesting\Application\Comparison\ScoringPolicy;
use App\OrderTesting\Domain\Comparison\ComparisonScore;
use Yiisoft\Html\Html;

use function implode;
use function number_format;
use function rtrim;

/**
 * The unified scoring (version 2), explained once for every page that shows a score — the Manage Orders /
 * Practice Orders comparison and the AI Order Training result — and the result's serious mistakes. The
 * weights are printed from {@see ComparisonScorer}, the table the arithmetic uses, never retyped.
 */
final class UnifiedScoringExplained
{
    /** The version label and the serious mistakes, under the overall score. */
    public static function summary(ComparisonScore $score): string
    {
        $policy = ScoringPolicy::forVersion($score->version);
        $out = '<p class="ot-policy util-muted">' . Html::encode($policy->label()) . '</p>';

        if ($score->criticalErrors !== []) {
            $out .= '<div class="ot-critical" role="note"><strong>Serious mistakes</strong><ul>';

            foreach ($score->criticalErrors as $error) {
                $out .= '<li>' . Html::encode($error) . '</li>';
            }

            $out .= '</ul><span class="util-muted">Shown for review; they do not change the score.</span></div>';
        }

        return $out;
    }

    /** The "How this score is calculated" text for a version 2 score. */
    public static function details(ComparisonScore $score): string
    {
        $sections = [];

        foreach (ComparisonScorer::V2_SECTIONS as $title => $weight) {
            $sections[] = self::heading($title) . ' ' . self::n($weight) . '%';
        }

        $fields = [];

        foreach (ComparisonScorer::V2_FIELDS as $title => $weights) {
            $parts = [];

            foreach ($weights as $label => $weight) {
                $parts[] = $label . ' ' . self::n($weight) . '%';
            }

            $fields[] = '<strong>' . Html::encode(self::heading($title)) . '</strong>: ' . Html::encode(implode(', ', $parts));
        }

        $facets = [];

        foreach (ComparisonScorer::V2_FACETS as $label => $weight) {
            $facets[] = ($label === 'Combinations' ? 'Size / combination' : ($label === 'Additions' ? 'Extras / add-ons' : $label)) . ' ' . self::n($weight) . '%';
        }

        $applied = [];

        foreach ($score->sections as $section) {
            if ($section->weight > 0 && $section->percent !== null && !$section->informationalOnly) {
                $applied[] = self::heading($section->title) . ' ' . number_format($section->weight, 2) . '%';
            }
        }

        return '<p class="util-muted">The same scoring for Manage Orders, Practice Orders and AI Order Training. '
            . 'Sections: ' . Html::encode(implode(', ', $sections)) . ' — 100 in all. A section that does not apply '
            . 'gives its share to the others in proportion'
            . ($applied === [] ? '.' : '; on this order: ' . Html::encode(implode(', ', $applied)) . '.')
            . ' Whether a section applies is decided from the original order only: Customer details when it has a '
            . 'customer name, Delivery address when it is a delivery.</p>'
            . '<p class="util-muted">Inside each section, the fields the original order holds share it: ' . implode('; ', $fields)
            . '. A field missing from the submitted order counts as wrong. An apartment / unit or an order note the '
            . 'original does not have also counts as wrong — it would change the delivery or the order; any other value '
            . 'only the submitted order has is shown but not charged, because the source often lacks it. The phone number '
            . 'is filled in automatically by Order58 and is not scored; card details, e-mail, status, prices, taxes and '
            . 'totals are shown for reference only.</p>'
            . '<p class="util-muted"><strong>Order items</strong>: every product line on either order counts once. A missing '
            . 'product and a product that was not ordered each count as a line worth nothing — so adding anything can never '
            . 'raise the score — and a wrong product is both. Within a matched product: ' . Html::encode(implode(', ', $facets))
            . '; an extra size, add-on or instruction the original does not have counts as wrong. Identical lines are '
            . 'combined first (two lines of one Egg Roll = one line of two); the same product with different options stays '
            . 'separate.</p>'
            . '<p class="util-muted">Equivalent writing is accepted: case, punctuation and spacing everywhere; the order of '
            . 'a name\'s words; "Ave" for "Avenue" and similar street abbreviations, "Apt 2" for "#2" or "Unit 2", '
            . '"2nd Fl" for "Floor 2", "NY" for "New York", '
            . 'a ZIP+4 for its ZIP; "please" and "thank you" in instructions; "take-out" for pickup, "credit card" for card. '
            . 'A different value is always different. The overall is kept between 0% and 100% and rounded at the end.</p>';
    }

    private static function heading(string $title): string
    {
        return match ($title) {
            ComparisonScorer::CUSTOMER => 'Customer details',
            ComparisonScorer::ORDER => 'Order details',
            default => $title,
        };
    }

    private static function n(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.');
    }
}
