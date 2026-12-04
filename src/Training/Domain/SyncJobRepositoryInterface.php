<?php

declare(strict_types=1);

namespace App\Training\Domain;

use DateTimeImmutable;

/**
 * The record of each Original Order synchronisation: who asked, for what, and how far it got.
 *
 * It is not a queue. A sync runs inside the request that started it; this row is what lets a second
 * press join it instead of starting another, and what the dialog reads to draw progress meanwhile.
 */
interface SyncJobRepositoryInterface
{
    /**
     * Start a sync for this store, or join the one already running.
     *
     * A sync whose heartbeat stopped (its request died) is closed as interrupted first, so a crash never
     * blocks the store.
     *
     * @return array{0: int, 1: bool} the job id, and whether it was an existing one
     */
    public function createOrJoin(
        int $accountId,
        SyncDateRange $range,
        string $requestedByType,
        int $requestedById,
        DateTimeImmutable $now,
    ): array;

    public function find(int $id): ?SyncJob;

    /** @return list<SyncJob> the syncs running now, oldest first */
    public function active(DateTimeImmutable $now): array;

    /** Close every running sync whose heartbeat stopped. @return int how many */
    public function closeInterrupted(DateTimeImmutable $now): int;

    /**
     * Take a PENDING job to work it. Conditional, so only one request ever runs a job.
     */
    public function claim(int $id, string $token, DateTimeImmutable $now, DateTimeImmutable $heartbeatUntil): bool;

    /**
     * Write progress and renew the heartbeat.
     *
     * @param array<string, int|string|null> $counters column => value
     */
    public function progress(int $id, string $token, array $counters, DateTimeImmutable $now, DateTimeImmutable $heartbeatUntil): void;

    /**
     * Close the job, with its final counters and the per-order outcomes worth keeping.
     *
     * @param array<string, int|string|null> $counters
     * @param list<array{order: int, outcome: string, items: string, attempts: int, error: ?string}> $orders
     */
    public function finish(int $id, string $token, SyncJobStatus $status, array $counters, array $orders, ?string $message, DateTimeImmutable $now): void;
}
