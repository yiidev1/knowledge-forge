<?php

declare(strict_types=1);

namespace App\Training\Domain;

/**
 * One row of the AI Order Training listing.
 *
 * Only what the row shows or needs to decide readiness — the provider's full record and the items stay in
 * the tables. `$phone` and `$host` feed the Practice Order link and are never printed.
 */
final readonly class TrainingOrder
{
    public function __construct(
        public OrderSource $source,
        public int $accountId,
        public int $sourceOrderId,
        public string $storeName,
        public ?string $type,
        public ?int $createdAt,
        public ?string $timezone,
        public bool $inOriginal,
        public bool $inCase,
        /** PENDING, SYNCED, EMPTY or FAILED for an Original Order; null for a Case Order (its lines arrive with it). */
        public ?string $itemsStatus,
        public ?string $host,
        public ?string $phone,
        /** False when the store is missing from the mirror — the order cannot be practised. */
        public bool $storeKnown = true,
        /** The order's final total as Order58 sent it (`total_amount`), as stored; null when it has none. */
        public ?string $totalAmount = null,
    ) {}
}
