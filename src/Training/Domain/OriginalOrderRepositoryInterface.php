<?php

declare(strict_types=1);

namespace App\Training\Domain;

use DateTimeImmutable;

/** The Original Order tables. Never the Case Order mirror. */
interface OriginalOrderRepositoryInterface
{
    /**
     * What is already stored for these orders of one store, in one query per 500.
     *
     * @param list<int> $sourceOrderIds
     *
     * @return array<int, array{hash: string, itemsStatus: string, itemsHash: ?string, itemsSyncedAt: ?DateTimeImmutable, updatedAt: ?int}>
     */
    public function statesFor(int $accountId, array $sourceOrderIds): array;

    /**
     * Store one chunk of orders with their items, in ONE transaction.
     *
     *  - Complete orders are inserted or updated in one multi-row statement; the lines of those whose
     *    items changed are replaced with one delete and one multi-row insert.
     *  - A NEW order whose items failed is stored as FAILED, so it is listed but never Ready.
     *  - An EXISTING order whose items failed is left exactly as it was (order and items) — a changed
     *    order is not half-updated — and only its error is noted.
     *
     * @param list<OrderSnapshot> $snapshots
     */
    public function save(int $accountId, array $snapshots, DateTimeImmutable $now): void;
}
