<?php

declare(strict_types=1);

namespace App\Training\Client;

use Closure;

/**
 * Order58's two Original Order endpoints. Payment secrets are removed before anything is returned.
 */
interface OriginalOrderClientInterface
{
    /**
     * One store's orders for an inclusive date range — the whole range in one answer.
     *
     * @return list<array<array-key, mixed>> each order, redacted
     *
     * @throws OriginalOrderApiFailed
     */
    public function listOrders(int $accountId, string $dateFrom, string $dateTo): array;

    /**
     * The items of several orders, requested in parallel.
     *
     * Order58 takes one order per request (verified 2026-12-04: a list, an array or no order id are all
     * refused), so this sends one request per order, at most `$concurrency` at a time, on reused
     * connections. One order's failure is that order's answer; it never fails the others.
     *
     * @param list<int> $sourceOrderIds
     * @param Closure(int): void|null $onAnswer called once per order as its answer arrives (for progress)
     *
     * @return array<int, array{items: list<array<array-key, mixed>>, hash: string}|OriginalOrderApiFailed>
     *         keyed by order id: the redacted items and a fingerprint of them, or why there are none
     */
    public function listItemsFor(int $accountId, array $sourceOrderIds, int $concurrency, ?Closure $onAnswer = null): array;
}
