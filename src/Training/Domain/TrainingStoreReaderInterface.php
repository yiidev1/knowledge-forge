<?php

declare(strict_types=1);

namespace App\Training\Domain;

/** The synchronised store mirror, read for the filter and the sync modal. */
interface TrainingStoreReaderInterface
{
    /** @return list<TrainingStore> by name */
    public function all(bool $agentScope): array;

    public function find(int $accountId): ?TrainingStore;
}
