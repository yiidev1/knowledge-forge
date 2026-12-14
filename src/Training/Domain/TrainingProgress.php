<?php

declare(strict_types=1);

namespace App\Training\Domain;

use function is_string;

/**
 * Where one person stands on one order, for the Agent and Trainee Panels' status column and quick filters.
 *
 * Nothing new is decided here: it is the listing's existing reading of a person's attempts
 * ({@see \App\Training\Infrastructure\DbTrainingAttemptRepository::trainingStatesFor()}) in four words —
 * a started, unfinished training comes first; otherwise the newest outcome counts; a session that was only
 * opened (no call yet) is a draft and counts as nothing, as everywhere else ({@see TrainingAttempt::isStarted()}).
 */
enum TrainingProgress: string
{
    case NotStarted = 'not_started';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /** The `training` query parameter; anything unknown means "no filter". */
    public static function fromRequest(mixed $raw): ?self
    {
        return is_string($raw) ? self::tryFrom($raw) : null;
    }

    /** @param array{stage: ?string, results: int, last: ?string}|null $state one order's entry of `trainingStatesFor()` */
    public static function ofState(?array $state): self
    {
        return match (true) {
            $state === null => self::NotStarted,
            $state['stage'] === 'IN_PROGRESS', $state['stage'] === 'AWAITING' => self::InProgress,
            $state['last'] === 'COMPLETED' => self::Completed,
            $state['last'] === 'CANCELLED' => self::Cancelled,
            default => self::NotStarted,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::NotStarted => 'Not Started',
            self::InProgress => 'In Progress',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }
}
