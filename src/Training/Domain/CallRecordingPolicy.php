<?php

declare(strict_types=1);

namespace App\Training\Domain;

use function in_array;
use function max;

/**
 * Which training attempts are recorded (owner request 2026-12-10: "save one call recording for every five training
 * attempts"): every Nth attempt of each person, counted when the attempt's first call connects.
 *
 * - Per person, not per order, store, order type or AI provider. Agents and trainees are one person — the same
 *   Order58 `admin_id` in two roles ({@see \App\Training\Application\AttemptOwnership}).
 * - Only agents and trainees are counted: an administrator's or operation user's own attempt is not, and neither is
 *   an attempt made under Login as User (it is the administrator speaking, not the trainee).
 * - Off: no attempt is counted or recorded. The decision of an attempt already counted is kept, whatever the
 *   interval later becomes; the interval applies to the numbers handed out after it changed (number % interval).
 */
final readonly class CallRecordingPolicy
{
    public function __construct(
        public bool $enabled = false,
        public int $interval = 5,
    ) {}

    /** Whether this attempt takes part in its person's sequence at all. */
    public function counts(string $actorType, ?int $impersonationSessionId): bool
    {
        return $this->enabled && $impersonationSessionId === null && in_array($actorType, ['AGENT', 'TRAINEE'], true);
    }

    /** The sequence an attempt is counted in: one per person (agent and trainee roles of one Order58 user together). */
    public static function personKey(int $actorId): string
    {
        return 'person:' . $actorId;
    }

    /** Whether the attempt with this number in its person's sequence is recorded. */
    public function selects(int $number): bool
    {
        return $this->enabled && $number > 0 && $number % max(1, $this->interval) === 0;
    }
}
