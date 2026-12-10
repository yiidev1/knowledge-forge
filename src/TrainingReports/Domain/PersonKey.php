<?php

declare(strict_types=1);

namespace App\TrainingReports\Domain;

use function in_array;

/**
 * One person in the reports: who an attempt belongs to, by the rule AI Order Training already uses
 * (`App\Training\Application\AttemptOwnership`).
 *
 * Agents and trainees are the same Order58 account in different roles (both store Order58's own `admin_id`), so
 * their attempts are one person — group `person`. Administrators (`admin_users.id`) and operation users are their
 * own realms and are never merged with anyone else.
 */
final readonly class PersonKey
{
    public const PERSON = 'person';
    public const ADMIN = 'admin';
    public const OPERATION = 'operation';
    public const GROUPS = [self::PERSON, self::ADMIN, self::OPERATION];

    private function __construct(
        public string $group,
        public int $id,
    ) {}

    public static function of(string $group, int $id): ?self
    {
        return in_array($group, self::GROUPS, true) && $id > 0 ? new self($group, $id) : null;
    }

    /** The person an attempt with this stored realm and id belongs to. */
    public static function forActor(string $actorType, int $actorId): ?self
    {
        return match ($actorType) {
            'AGENT', 'TRAINEE' => self::of(self::PERSON, $actorId),
            'ADMIN' => self::of(self::ADMIN, $actorId),
            'OPERATION' => self::of(self::OPERATION, $actorId),
            default => null,
        };
    }

    /** `person:123` — the form used in a query parameter. */
    public static function parse(string $value): ?self
    {
        $parts = explode(':', $value, 2);

        if (count($parts) !== 2 || !ctype_digit($parts[1])) {
            return null;
        }

        return self::of($parts[0], (int) $parts[1]);
    }

    public function toString(): string
    {
        return $this->group . ':' . $this->id;
    }

    /** @return non-empty-list<string> the stored `actor_type` values that, with this id, are this person */
    public function actorTypes(): array
    {
        return match ($this->group) {
            self::PERSON => ['AGENT', 'TRAINEE'],
            self::ADMIN => ['ADMIN'],
            default => ['OPERATION'],
        };
    }
}
