<?php

declare(strict_types=1);

namespace App\Training\Domain;

/**
 * "Only the orders where I stand like this": a progress and whose attempts decide it.
 *
 * The person comes from the signed-in (effective) identity, never from the request, so the filter can only
 * ever read the reader's own training.
 */
final readonly class TrainingProgressFilter
{
    /** @param non-empty-list<string> $actorTypes the recorded types that are this person (AttemptOwnership::typesFor) */
    public function __construct(
        public TrainingProgress $progress,
        public array $actorTypes,
        public int $actorId,
    ) {}
}
