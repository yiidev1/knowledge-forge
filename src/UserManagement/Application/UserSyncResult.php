<?php

declare(strict_types=1);

namespace App\UserManagement\Application;

use App\Order58\Domain\SyncProgress;

/** How a Sync Users press ended: completed (with counts), failed (with a code), or refused as busy. */
final readonly class UserSyncResult
{
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';
    public const BUSY = 'busy';

    private function __construct(
        public string $kind,
        public ?int $runId = null,
        public ?SyncProgress $progress = null,
        public ?string $errorCode = null,
        public bool $warnings = false,
    ) {}

    public static function completed(int $runId, SyncProgress $progress, bool $warnings): self
    {
        return new self(self::COMPLETED, $runId, $progress, warnings: $warnings);
    }

    public static function failed(int $runId, string $errorCode, SyncProgress $progress): self
    {
        return new self(self::FAILED, $runId, $progress, $errorCode);
    }

    public static function busy(): self
    {
        return new self(self::BUSY);
    }
}
