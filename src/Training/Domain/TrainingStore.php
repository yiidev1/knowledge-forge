<?php

declare(strict_types=1);

namespace App\Training\Domain;

/** A store as the filter and the sync modal list it: Order58's account id, never our primary key. */
final readonly class TrainingStore
{
    public function __construct(
        public int $accountId,
        public string $name,
        public ?string $company,
    ) {}

    public function label(): string
    {
        return $this->name . ($this->company !== null && $this->company !== '' ? ' · ' . $this->company : '')
            . ' (#' . $this->accountId . ')';
    }
}
