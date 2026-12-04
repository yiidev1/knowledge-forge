<?php

declare(strict_types=1);

namespace App\Training\Application;

use App\Shared\Application\Time\AppTimeZone;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Web\Actor\CurrentActor;
use App\Training\Domain\SyncDateRange;
use App\Training\Domain\SyncJobRepositoryInterface;
use App\Training\Domain\TrainingStoreReaderInterface;

use function is_scalar;
use function preg_match;
use function trim;

/**
 * Accepts a Sync Orders press: validates it, then starts a job or joins the store's running one.
 *
 * The browser's own checks are a convenience; these are the rules. Nothing is fetched here — the job is
 * worked by {@see OriginalOrderSyncRunner}, one bounded step at a time.
 */
final readonly class OriginalOrderSyncService
{
    public function __construct(
        private TrainingStoreReaderInterface $stores,
        private SyncJobRepositoryInterface $jobs,
        private CurrentActor $actor,
        private ClockInterface $clock,
        private AppTimeZone $timeZone,
        private SyncSettings $settings = new SyncSettings(),
    ) {}

    public function request(mixed $store, mixed $dateFrom, mixed $dateTo): SyncRequestResult
    {
        // Who asks is the gate's answer, never a posted value. Agents never reach this route; this is the
        // second lock.
        [$type, $id] = match (true) {
            $this->actor->isAdmin() => ['ADMIN', $this->actor->adminId()],
            $this->actor->isOperation() => ['OPERATION', $this->actor->operationId()],
            default => [null, null],
        };

        if ($type === null || $id === null) {
            return SyncRequestResult::refused(['form' => 'Only administrators and operation users can synchronise orders.']);
        }

        $errors = [];
        $accountId = self::accountId($store);
        $known = $accountId === null ? null : $this->stores->find($accountId);

        if ($known === null) {
            $errors['store'] = 'Choose a store from the list.';
        }

        $today = $this->clock->now()->setTimezone($this->timeZone->zone());
        [$range, $rangeError] = SyncDateRange::create(self::text($dateFrom), self::text($dateTo), $this->settings->maxDates, $today);

        if ($range === null) {
            $errors['dates'] = (string) $rangeError;
        }

        if ($errors !== [] || $range === null || $known === null) {
            return SyncRequestResult::refused($errors);
        }

        [$jobId, $joined] = $this->jobs->createOrJoin($known->accountId, $range, $type, $id, $this->clock->now());
        $job = $this->jobs->find($jobId);

        return $job === null
            ? SyncRequestResult::refused(['form' => 'The synchronisation could not be started.'])
            : SyncRequestResult::started($job, $joined);
    }

    private static function accountId(mixed $raw): ?int
    {
        $value = self::text($raw);

        return preg_match('/\A[1-9]\d{0,17}\z/', $value) === 1 ? (int) $value : null;
    }

    private static function text(mixed $raw): string
    {
        return is_scalar($raw) ? trim((string) $raw) : '';
    }
}
