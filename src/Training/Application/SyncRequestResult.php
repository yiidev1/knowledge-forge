<?php

declare(strict_types=1);

namespace App\Training\Application;

use App\Training\Domain\SyncJob;

/** What a Sync Orders press came to: a job (new or joined), or the field-level reasons it was refused. */
final readonly class SyncRequestResult
{
    /** @param array<string, string> $errors field => message */
    private function __construct(
        public ?SyncJob $job,
        public bool $joined,
        public array $errors,
    ) {}

    public static function started(SyncJob $job, bool $joined): self
    {
        return new self($job, $joined, []);
    }

    /** @param array<string, string> $errors */
    public static function refused(array $errors): self
    {
        return new self(null, false, $errors);
    }

    public function isAccepted(): bool
    {
        return $this->job !== null;
    }
}
