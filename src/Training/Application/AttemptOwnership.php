<?php

declare(strict_types=1);

namespace App\Training\Application;

use App\OrderTesting\Domain\InitiatorType;

use function in_array;

/**
 * Which recorded actor types count as "this person's own" training attempts.
 *
 * An attempt stores the realm it was made in (`actor_type`) beside the id. For administrators and operation
 * users that pair is the person. **Agents and trainees are the same Order58 account in different roles**:
 * both carry Order58's own `admin_id` (the provider's primary key, unique in the `order58_agents` mirror),
 * and Order58 changes a person's role by changing `user_type` on that same account. So a trainee who becomes
 * an agent — or the reverse — must still see the attempts they made in the other role.
 *
 * The answer is used only to READ: an attempt's stored `actor_type` is never changed, so history keeps
 * saying TRAINEE for what was done as a trainee. And it widens nothing across people: the id must still
 * match, and the Order58 realms are never mixed with administrators (`admin_users.id` is another numbering).
 */
final class AttemptOwnership
{
    /**
     * @return non-empty-list<string> the `actor_type` values that, with the same id, belong to this person
     */
    public static function typesFor(InitiatorType $current): array
    {
        return match ($current) {
            InitiatorType::Agent, InitiatorType::Trainee => [InitiatorType::Agent->value, InitiatorType::Trainee->value],
            InitiatorType::Admin, InitiatorType::Operation => [$current->value],
        };
    }

    /** Whether a recorded attempt (type + id) is this person's own. */
    public static function owns(InitiatorType $current, int $currentId, string $actorType, int $actorId): bool
    {
        return $actorId === $currentId && in_array($actorType, self::typesFor($current), true);
    }
}
