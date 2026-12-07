<?php

declare(strict_types=1);

namespace App\Order58\Domain;

use DateTimeImmutable;

/**
 * Persistence for the synchronization state machine.
 *
 * {@see enqueue()} is coalescing: it returns null when an active run of the same operation already exists
 * (the database's unique `active_key` rejects the duplicate), so a second Sync click never doubles the
 * load on Order58. {@see claim()} is the atomic worker claim.
 */
interface SyncRunRepositoryInterface
{
    /**
     * Inserts a pending run, or returns null if an active run of the same (type, scope) already exists.
     *
     * @return int|null The new run id, or null when coalesced.
     */
    public function enqueue(
        Order58SyncType $type,
        ?int $scopeRef,
        ?int $requestedByAdminId,
        DateTimeImmutable $now,
    ): ?int;

    /**
     * Whether an active (pending|running) run of this operation exists — drives the disabled button state.
     */
    public function hasActive(Order58SyncType $type, ?int $scopeRef): bool;

    /**
     * Records a run that the caller executes itself, right now, instead of leaving it for the worker: inserted
     * directly as `running` (never `pending`, so no worker ever claims it) under the same one-active-run-per-type
     * guarantee as {@see enqueue()}. Used by User Management's Sync Users, which runs the agents sync in the
     * request.
     *
     * @return int|null the run id, or null when a run of this type is already queued or running
     */
    public function startNow(Order58SyncType $type, ?int $scopeRef, ?int $requestedByAdminId, DateTimeImmutable $now): ?int;

    /**
     * @return list<SyncRun> Pending or resumable-running runs whose backoff has elapsed, oldest first.
     */
    public function findClaimable(int $limit, DateTimeImmutable $now): array;

    /**
     * Atomically transitions a run to `running` (from `pending`, or re-stamps a `running` one it is
     * resuming). Returns true if this worker holds the claim.
     */
    public function claim(int $id, DateTimeImmutable $now): bool;

    /**
     * Persists the page cursor + counters mid-run without changing status (resumable progress).
     */
    public function saveProgress(int $id, SyncProgress $progress, DateTimeImmutable $now): void;

    /**
     * Terminal transition: completed | completed_with_warnings | failed, with final counters and a
     * sanitized error/warning summary.
     */
    public function finish(
        int $id,
        SyncRunStatus $status,
        SyncProgress $progress,
        ?string $errorCode,
        ?string $errorMessage,
        DateTimeImmutable $now,
    ): void;

    /**
     * Returns a transiently-failed run to `pending` with a future retry time (preserving progress/cursor).
     */
    public function requeue(
        int $id,
        DateTimeImmutable $nextAttemptAt,
        ?string $errorCode,
        ?string $errorMessage,
        DateTimeImmutable $now,
    ): void;

    /**
     * Returns runs stuck in `running` since before $threshold to `pending`.
     *
     * @return int Number recovered.
     */
    public function recoverStuck(DateTimeImmutable $threshold, DateTimeImmutable $now): int;

    public function findById(int $id): ?SyncRun;

    /**
     * The latest run per top-level operation type (stores, knowledge, agents, rules), for the "latest status"
     * panels on Data Management and the Rules report.
     *
     * @return array<string, SyncRun> Keyed by {@see Order58SyncType::value}.
     */
    public function latestByType(): array;

    /**
     * The most recent *successful* completion time per top-level type — the latest `completed_at` among runs
     * with status `completed` or `completed_with_warnings`. A failed run never appears here, so it can never
     * overwrite the last-successful timestamp. One grouped query (no per-type N+1).
     *
     * @return array<string, DateTimeImmutable> Keyed by {@see Order58SyncType::value}; missing when a type has
     *                                           never succeeded.
     */
    public function lastSuccessfulAtByType(): array;

    /**
     * The most recent completed `health` run, for the API-status panel (rendered from local state).
     */
    public function latestHealth(): ?SyncRun;

    /**
     * @return list<SyncRun> Recent runs, newest first, for the history table.
     */
    public function recent(int $limit): array;

    public function countActive(): int;
}
