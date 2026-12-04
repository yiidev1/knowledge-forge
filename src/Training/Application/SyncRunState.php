<?php

declare(strict_types=1);

namespace App\Training\Application;

/**
 * What one running synchronisation has counted so far. Lives for one run, in memory; written to the job
 * row as progress and, once, as the per-order record.
 *
 * @internal to {@see OriginalOrderSyncRunner}
 */
final class SyncRunState
{
    public string $stage = 'LIST';
    public int $listAttempts = 0;
    public int $received = 0;
    public int $skipped = 0;
    public int $inserted = 0;
    public int $updated = 0;
    public int $unchanged = 0;
    public int $itemsSkipped = 0;
    public int $itemsSynced = 0;
    public int $itemsFailed = 0;
    /** Item answers that arrived for the chunk being fetched, before it is saved — live progress only. */
    public int $fetchedInChunk = 0;
    public int $rateLimitWaited = 0;
    public ?string $retryAfter = null;

    /** @var array<int, string> order id => INSERTED | UPDATED | UNCHANGED */
    public array $outcome = [];

    /** @var array<int, string> order id => SYNCED | EMPTY | SKIPPED | FAILED */
    public array $items = [];

    /** @var array<int, int> order id => item requests that failed */
    public array $attempts = [];

    /** @var array<int, string> order id => why its items are missing */
    public array $errors = [];

    /** @return array<string, int|string> the job row's progress columns, with what is in flight */
    public function counters(): array
    {
        return ['stage' => $this->stage, 'items_synced' => $this->itemsSynced + $this->fetchedInChunk] + $this->totals();
    }

    /** @return array<string, int> the job row's columns as they stand when the run ends */
    public function totals(): array
    {
        return [
            'orders_received' => $this->received,
            'orders_inserted' => $this->inserted,
            'orders_updated' => $this->updated,
            'orders_unchanged' => $this->unchanged,
            'orders_skipped' => $this->skipped,
            'items_synced' => $this->itemsSynced,
            'items_skipped' => $this->itemsSkipped,
            'items_failed' => $this->itemsFailed,
            'list_attempts' => $this->listAttempts,
        ];
    }

    /** @return list<array{order: int, outcome: string, items: string, attempts: int, error: ?string}> */
    public function outcomes(): array
    {
        $rows = [];

        foreach ($this->outcome as $orderId => $outcome) {
            $rows[] = [
                'order' => $orderId,
                'outcome' => $outcome,
                // Not reached: the run stopped before this order's chunk.
                'items' => $this->items[$orderId] ?? 'PENDING',
                'attempts' => $this->attempts[$orderId] ?? 0,
                'error' => $this->errors[$orderId] ?? null,
            ];
        }

        return $rows;
    }
}
