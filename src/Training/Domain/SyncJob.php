<?php

declare(strict_types=1);

namespace App\Training\Domain;

use DateTimeImmutable;

use function max;
use function round;

/**
 * One Original Order synchronisation, as the sync dialog reads it.
 *
 * Counts only — never an order's contents — so a status answer can be shown to anyone allowed to sync.
 */
final readonly class SyncJob
{
    /**
     * @param list<array{order: int, error: string}> $failedOrders the orders whose items could not be fetched (first few)
     */
    public function __construct(
        public int $id,
        public int $accountId,
        public string $dateFrom,
        public string $dateTo,
        public SyncJobStatus $status,
        /** LIST while the orders are asked for, ITEMS while items are fetched and saved, DONE. */
        public string $stage,
        public int $ordersReceived,
        public int $ordersInserted,
        public int $ordersUpdated,
        public int $ordersUnchanged,
        public int $ordersSkipped,
        public int $itemsSynced,
        public int $itemsSkipped,
        public int $itemsFailed,
        public ?string $errorSummary,
        /** Set while the sync waits out an Order58 Retry-After. */
        public ?DateTimeImmutable $retryAfter,
        public ?DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $finishedAt,
        public array $failedOrders = [],
    ) {}

    public function ordersProcessed(): int
    {
        return $this->ordersInserted + $this->ordersUpdated + $this->ordersUnchanged;
    }

    /** Orders whose items are still to come: everything processed, less what was skipped, saved or failed. */
    public function itemsPending(): int
    {
        if ($this->status->isFinished()) {
            return 0;
        }

        return max(0, $this->ordersProcessed() - $this->itemsSkipped - $this->itemsSynced - $this->itemsFailed);
    }

    public function errors(): int
    {
        return $this->ordersSkipped + $this->itemsFailed + ($this->status === SyncJobStatus::Failed ? 1 : 0);
    }

    public function elapsedSeconds(DateTimeImmutable $now): ?float
    {
        if ($this->startedAt === null) {
            return null;
        }

        $end = $this->finishedAt ?? $now;

        return round(max(0, $end->getTimestamp() - $this->startedAt->getTimestamp()), 1);
    }

    /** @return array<string, mixed> */
    public function toArray(?DateTimeImmutable $now = null): array
    {
        return [
            'id' => $this->id,
            'store' => $this->accountId,
            'dateFrom' => $this->dateFrom,
            'dateTo' => $this->dateTo,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'finished' => $this->status->isFinished(),
            'stage' => $this->stage,
            'ordersReceived' => $this->ordersReceived,
            'ordersProcessed' => $this->ordersProcessed(),
            'ordersInserted' => $this->ordersInserted,
            'ordersUpdated' => $this->ordersUpdated,
            'ordersUnchanged' => $this->ordersUnchanged,
            'ordersSkipped' => $this->ordersSkipped,
            'itemsSynced' => $this->itemsSynced,
            'itemsSkipped' => $this->itemsSkipped,
            'itemsFailed' => $this->itemsFailed,
            'itemsPending' => $this->itemsPending(),
            'errors' => $this->errors(),
            'message' => $this->errorSummary,
            'retryAfter' => $this->retryAfter?->format(DATE_ATOM),
            'elapsedSeconds' => $now === null ? null : $this->elapsedSeconds($now),
            'failedOrders' => $this->failedOrders,
        ];
    }
}
