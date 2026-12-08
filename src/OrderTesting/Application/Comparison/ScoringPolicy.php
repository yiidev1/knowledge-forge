<?php

declare(strict_types=1);

namespace App\OrderTesting\Application\Comparison;

/**
 * How an order comparison is scored — ONE policy for Manage Orders, Practice Orders and AI Order Training.
 *
 * Version 2 (the unified policy, approved 2026-12-08) is the only one new results use. Version 1 is kept
 * solely so results submitted before version 2 went live keep the score they were shown (they were never
 * stored — they are recalculated per view); see {@see ScoringPolicies}.
 *
 * ## Version 2, in one table
 *
 * | Section          | Weight | Applies when (decided from the ORIGINAL order)                    |
 * |------------------|-------:|-------------------------------------------------------------------|
 * | Customer details |     15 | the original has a customer name                                  |
 * | Order details    |     20 | always                                                            |
 * | Delivery address |     15 | the original order is a delivery and holds an address             |
 * | Order items      |     50 | always (an original with no products is not scorable at all)      |
 *
 * A section that does not apply gives its weight to the others in proportion (a pickup order: Customer
 * 17.65, Order 23.53, Items 58.82). Inside a section, the same rule applies to its fields.
 *
 * The weights themselves are declared once, in {@see ComparisonScorer} (`V2_SECTIONS`, `V2_FIELDS`,
 * `V2_FACETS`), next to the arithmetic that uses them. Phone (filled in automatically by Order58 from the Practice Order link), e-mail
 * (never asked), the card's digits / expiry / billing ZIP (never given out), the status, prices, taxes
 * and totals are shown for reference only and never scored.
 */
final readonly class ScoringPolicy
{
    public const V1 = 1;
    public const V2 = 2;

    /** Rows shown on the result page that version 2 never scores, and why (printed beside them). */
    public const REFERENCE_ONLY = [
        'Phone' => 'Filled in automatically',
        'Email' => 'Not scored',
        'Card' => 'Not scored',
        'Expiration date' => 'Not scored',
        'Billing ZIP' => 'Not scored',
        'Destination' => 'Not scored',
    ];

    private function __construct(public int $version) {}

    public static function v1(): self
    {
        return new self(self::V1);
    }

    public static function v2(): self
    {
        return new self(self::V2);
    }

    public static function forVersion(int $version): self
    {
        return $version === self::V2 ? self::v2() : self::v1();
    }

    public function isUnified(): bool
    {
        return $this->version === self::V2;
    }

    public function label(): string
    {
        return $this->isUnified() ? 'Unified scoring (v2)' : 'Earlier scoring method (v1)';
    }
}
