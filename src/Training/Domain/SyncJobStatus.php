<?php

declare(strict_types=1);

namespace App\Training\Domain;

/** Where one Original Order synchronisation job stands. */
enum SyncJobStatus: string
{
    case Pending = 'PENDING';
    case Running = 'RUNNING';
    case Completed = 'COMPLETED';
    /** Finished, but some orders' items could not be fetched. They can be retried. */
    case Partial = 'PARTIAL';
    case Failed = 'FAILED';

    public function isFinished(): bool
    {
        return $this === self::Completed || $this === self::Partial || $this === self::Failed;
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting to start',
            self::Running => 'Synchronising',
            self::Completed => 'Completed',
            self::Partial => 'Completed with failures',
            self::Failed => 'Failed',
        };
    }
}
