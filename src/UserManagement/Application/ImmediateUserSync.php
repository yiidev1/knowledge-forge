<?php

declare(strict_types=1);

namespace App\UserManagement\Application;

use App\Order58\Application\Sync\AgentsSyncHandler;
use App\Order58\Domain\Order58SyncType;
use App\Order58\Domain\SyncProgress;
use App\Order58\Domain\SyncRunRepositoryInterface;
use App\Order58\Domain\SyncRunStatus;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Infrastructure\Log\SecretRedactor;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * "Sync Users" on User Management: the existing Order58 agents sync, run in the request instead of queued.
 *
 * ## The same sync, executed now
 *
 * The work is {@see AgentsSyncHandler} — the class the background worker runs for an `agents` run (and so for
 * Order58 Data Management's Sync Agents and the schedule): the Integration API's paginated agent list, every
 * type and status, upserted into `order58_agents` by `admin_id`, unchanged rows only marked seen, accounts no
 * longer returned marked `inactive`. Nothing about it is copied or changed here.
 *
 * What differs is only who drives it. The run is recorded in `integration_sync_runs` as usual but inserted
 * directly as `running` ({@see SyncRunRepositoryInterface::startNow()}), so no worker ever claims it, and this
 * class calls the handler pass after pass until it finishes — the loop the worker would spread over several
 * cron ticks. The same one-active-run-per-type key is the lock: if an agents sync is already queued or running
 * (the schedule, Sync Agents, another click), nothing starts and the caller is told so.
 *
 * ## Failures
 *
 * A failure the worker would retry later (Order58 unreachable, a timeout) is recorded as `failed` here instead —
 * this button never leaves a run behind for the queue; the administrator sees the error and can press again.
 * Rows already saved before a failure stay, exactly as with the worker.
 */
final readonly class ImmediateUserSync
{
    /** The worker's pages-per-pass limit still applies to each pass; this caps the passes (a runaway guard). */
    private const MAX_PASSES = 200;

    public function __construct(
        private SyncRunRepositoryInterface $runs,
        private AgentsSyncHandler $agents,
        private ClockInterface $clock,
        private SecretRedactor $redactor,
        private LoggerInterface $logger,
    ) {}

    public function run(int $requestedByAdminId): UserSyncResult
    {
        $id = $this->runs->startNow(Order58SyncType::Agents, null, $requestedByAdminId, $this->clock->now());

        if ($id === null) {
            return UserSyncResult::busy();
        }

        $progress = new SyncProgress();

        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $run = $this->runs->findById($id);

            if ($run === null) {
                return UserSyncResult::failed($id, 'run_missing', $progress);
            }

            try {
                $outcome = $this->agents->handle($run, $this->clock->now());
            } catch (Throwable $e) {
                $this->logger->error('Sync Users stopped unexpectedly.', ['reason' => 'user_sync_exception', 'error_message' => $e->getMessage()]);
                $this->finish($id, SyncRunStatus::Failed, $run->progress(), 'unexpected_error', 'The sync stopped unexpectedly.');

                return UserSyncResult::failed($id, 'unexpected_error', $run->progress());
            }

            $progress = $outcome->progress;

            if ($outcome->terminalStatus !== null) {
                $this->finish($id, $outcome->terminalStatus, $progress, $outcome->errorCode, $outcome->errorMessage);

                return $outcome->terminalStatus === SyncRunStatus::Failed
                    ? UserSyncResult::failed($id, $outcome->errorCode ?? 'failed', $progress)
                    : UserSyncResult::completed($id, $progress, $outcome->terminalStatus === SyncRunStatus::CompletedWithWarnings);
            }

            if ($outcome->transientFailure) {
                // Not requeued for the worker: this button runs now or not at all.
                $this->finish($id, SyncRunStatus::Failed, $progress, $outcome->errorCode ?? 'transient_failure', $outcome->errorMessage);

                return UserSyncResult::failed($id, $outcome->errorCode ?? 'transient_failure', $progress);
            }

            // Partial: the handler saved its progress and next page; run the next pass now.
        }

        $this->finish($id, SyncRunStatus::Failed, $progress, 'too_many_passes', 'The sync did not finish within the pass limit.');

        return UserSyncResult::failed($id, 'too_many_passes', $progress);
    }

    private function finish(int $id, SyncRunStatus $status, SyncProgress $progress, ?string $code, ?string $message): void
    {
        $this->runs->finish(
            $id,
            $status,
            $progress,
            $code,
            $message === null ? null : $this->redactor->redactAndTruncate($message, 1000),
            $this->clock->now(),
        );
    }
}
