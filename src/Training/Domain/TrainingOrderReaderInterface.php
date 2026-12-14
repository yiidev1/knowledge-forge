<?php

declare(strict_types=1);

namespace App\Training\Domain;

/**
 * The listing, read entirely in SQL: filters, sort and page are applied by the database.
 *
 * `$agentScope` narrows to the stores an agent may practise on — the same rule the agent Practice
 * Orders pages use — and is enforced here, in the query, not by what the page chooses to show.
 */
interface TrainingOrderReaderInterface
{
    /** @return list<TrainingOrder> */
    public function page(TrainingOrderQuery $query, bool $agentScope): array;

    public function count(TrainingOrderQuery $query, bool $agentScope): int;

    /**
     * How many orders matching these filters (its own progress filter aside) each of one person's progresses
     * covers. Orders the person never trained are "not started", so the four add up to {@see count()}.
     *
     * @param non-empty-list<string> $actorTypes
     *
     * @return array{not_started: int, in_progress: int, completed: int, cancelled: int}
     */
    public function progressCounts(TrainingOrderQuery $query, bool $agentScope, array $actorTypes, int $actorId): array;

    public function find(OrderSource $source, int $accountId, int $sourceOrderId, bool $agentScope): ?TrainingOrder;
}
