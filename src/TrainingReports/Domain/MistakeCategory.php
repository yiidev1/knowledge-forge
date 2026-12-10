<?php

declare(strict_types=1);

namespace App\TrainingReports\Domain;

/**
 * The order-difference categories of Mistake Analysis — only what the STORED result of a completed attempt says
 * (`ai_training_attempts.result_json`, written once when the attempt was scored and never recalculated):
 *
 * - its Serious mistakes list (`critical`, the existing classification of `ComparisonScorer::criticalErrors()`:
 *   wrong order type, wrong payment method, wrong or missing delivery address, missing products, products added);
 * - its per-section counts (`sections[]`: matched / different / missing / extra per section; for "Order items"
 *   each count is a product line).
 *
 * The categories do not overlap: each underlying difference is counted in exactly one of them. Products missing
 * or added are counted from the item section (one per product line) and are also on the Serious mistakes list;
 * the other serious kinds count one per attempt (that is how the list states them). What the stored result does
 * NOT break down — which field of a product differed (quantity, size, option, instruction), name versus other
 * customer fields — is not invented here: the result page shows it per attempt.
 *
 * A difference is an ORDER MISMATCH between the original order and the Practice Order. It is not by itself proof of
 * a trainee mistake: the AI customer may have left a detail out (docs/finalProjectFlow.md §4.18, the Gemini
 * special-instruction limitation).
 */
enum MistakeCategory: string
{
    case MissingProducts = 'missing_products';
    case ExtraProducts = 'extra_products';
    case ProductDetails = 'product_details';
    case OrderType = 'order_type';
    case Payment = 'payment';
    case Address = 'address';
    case Customer = 'customer';

    public const ITEMS_SECTION = 'Order items';
    public const ADDRESS_SECTION = 'Delivery address';
    public const CUSTOMER_SECTION = 'Customer';

    public function label(): string
    {
        return match ($this) {
            self::MissingProducts => 'Missing products',
            self::ExtraProducts => 'Products added that were not ordered',
            self::ProductDetails => 'Products with different details',
            self::OrderType => 'Wrong order type (pickup / delivery)',
            self::Payment => 'Wrong payment method',
            self::Address => 'Wrong or missing delivery address',
            self::Customer => 'Customer details that differ',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::MissingProducts => 'Product lines of the original order not found in the Practice Order — one per product line. On the Serious mistakes list.',
            self::ExtraProducts => 'Product lines in the Practice Order that the original order does not have — one per product line. On the Serious mistakes list.',
            self::ProductDetails => 'Products present in both orders whose details differ (quantity, size, options or instructions — the stored result does not say which). One per product line.',
            self::OrderType => 'Pickup entered as delivery or the reverse. On the Serious mistakes list; one per attempt.',
            self::Payment => 'A different payment method. On the Serious mistakes list; one per attempt.',
            self::Address => 'Street address or ZIP code wrong or missing on a delivery order. On the Serious mistakes list; one per attempt; only delivery attempts are counted.',
            self::Customer => 'Compared customer fields (e.g. the name; the phone is not compared) that differ or are missing — one per field. Only attempts where the customer section was compared are counted.',
        };
    }

    /** On the result page's Serious mistakes list (the existing classification). */
    public function isSerious(): bool
    {
        return $this !== self::ProductDetails && $this !== self::Customer;
    }

    /** The Serious-mistakes message prefix (LIKE pattern) a kind is stored with, for the kinds counted per attempt. */
    public function seriousPattern(): ?string
    {
        return match ($this) {
            self::OrderType => 'Wrong order type%',
            self::Payment => 'Wrong payment method%',
            self::Address => 'Wrong or missing delivery address%',
            default => null,
        };
    }

    /**
     * The per-attempt SQL condition (over alias `a`) that the attempt shows this difference. Completed attempts only.
     *
     * The section checks are a COUNT over JSON_TABLE rather than EXISTS: MySQL 8.0 evaluates `EXISTS (SELECT … FROM
     * JSON_TABLE(a.result_json, …))` as false for every row (verified on 8.0.46), while the scalar form is correct.
     */
    public function condition(): string
    {
        $pattern = $this->seriousPattern();

        if ($pattern !== null) {
            return "(a.status = 'COMPLETED' AND JSON_SEARCH(a.result_json, 'one', '" . $pattern . "', NULL, '$.critical') IS NOT NULL)";
        }

        [$section, $expression] = match ($this) {
            self::MissingProducts => [self::ITEMS_SECTION, 's.missing'],
            self::ExtraProducts => [self::ITEMS_SECTION, 's.extra'],
            self::ProductDetails => [self::ITEMS_SECTION, 's.different'],
            default => [self::CUSTOMER_SECTION, 's.different + s.missing'],
        };

        return "(a.status = 'COMPLETED' AND (SELECT COUNT(*) FROM JSON_TABLE(a.result_json, '$.sections[*]' COLUMNS ("
            . self::sectionColumns() . ")) s WHERE s.title = '" . $section . "' AND " . $expression . ' > 0) > 0)';
    }

    /** The JSON_TABLE columns of a stored section. */
    public static function sectionColumns(): string
    {
        return "title VARCHAR(64) PATH '$.title', "
            . "different INT PATH '$.different' DEFAULT '0' ON EMPTY, "
            . "missing INT PATH '$.missing' DEFAULT '0' ON EMPTY, "
            . "extra INT PATH '$.extra' DEFAULT '0' ON EMPTY, "
            . "scored INT PATH '$.scored' DEFAULT '0' ON EMPTY";
    }
}
