<?php

declare(strict_types=1);

namespace App\Training\Application;

use function max;
use function min;

/**
 * The few limits the Original Order synchronisation runs under.
 *
 * There is no pause between requests and no cap on how many stores may synchronise. The brakes are the
 * provider's own (a 429 and its Retry-After), the per-store rule that one store has one sync at a time,
 * and a bounded number of parallel item requests.
 */
final readonly class SyncSettings
{
    /** Orders whose items are fetched and saved together: one transaction, then the memory is freed. */
    public const CHUNK = 100;

    /** How long a running sync's heartbeat stays valid. A sync that stops beating is treated as ended. */
    public const HEARTBEAT_SECONDS = 120;

    /** The longest one Retry-After wait inside a sync, and all of them together. */
    public const MAX_RATE_LIMIT_WAIT_SECONDS = 60;
    public const MAX_TOTAL_RATE_LIMIT_WAIT_SECONDS = 180;

    public function __construct(
        /** Inclusive calendar dates one request may name. */
        public int $maxDates = 7,
        /** Order-item requests sent to Order58 at the same time. */
        public int $concurrency = 8,
        /** Attempts for one order's items, and for the list request. */
        public int $maxAttempts = 3,
    ) {}

    /** A short pause before asking again after a temporary failure: 1 s, then 2 s, capped at 5 s. */
    public function retryPauseSeconds(int $attempt): int
    {
        return min(5, max(1, $attempt));
    }
}
