<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use App\Training\Domain\CallRecording;
use App\Training\Domain\CallRecordingPolicy;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Owner request (2026-12-10): "save one call recording for every five training attempts" — every Nth attempt of a
 * person, agents and trainees only, never under Login as User, nothing while the feature is off.
 */
final class CallRecordingPolicyTest extends TestCase
{
    public function testEveryFifthAttemptOfAPersonIsSelected(): void
    {
        $policy = new CallRecordingPolicy(true, 5);
        $selected = array_values(array_filter(range(1, 15), static fn(int $n): bool => $policy->selects($n)));

        self::assertSame([5, 10, 15], $selected);
        self::assertFalse($policy->selects(0));
        self::assertSame([2, 4, 6], array_values(array_filter(range(1, 6), static fn(int $n): bool => (new CallRecordingPolicy(true, 2))->selects($n))));
        self::assertSame([1, 2, 3], array_values(array_filter(range(1, 3), static fn(int $n): bool => (new CallRecordingPolicy(true, 1))->selects($n))));
    }

    public function testOnlyAgentsAndTraineesAreCountedAndNeverUnderLoginAsUser(): void
    {
        $policy = new CallRecordingPolicy(true, 5);

        self::assertTrue($policy->counts('AGENT', null));
        self::assertTrue($policy->counts('TRAINEE', null));
        self::assertFalse($policy->counts('ADMIN', null), 'an administrator\'s own training');
        self::assertFalse($policy->counts('OPERATION', null), 'an operation user\'s own training');
        self::assertFalse($policy->counts('AGENT', 42), 'Login as User: the administrator is speaking, not the trainee');
        // Agent and trainee roles of one Order58 user share one sequence.
        self::assertSame(CallRecordingPolicy::personKey(987650001), CallRecordingPolicy::personKey(987650001));
        self::assertSame('person:987650001', CallRecordingPolicy::personKey(987650001));
    }

    public function testNothingIsCountedOrSelectedWhileOff(): void
    {
        $off = new CallRecordingPolicy(false, 5);

        self::assertFalse($off->counts('AGENT', null));
        self::assertFalse($off->selects(5));
    }

    public function testARecordingStillArrivingLongAfterItsCallIsPartialOrFailed(): void
    {
        $now = new DateTimeImmutable('2026-12-10 12:00:00');
        $make = static fn(string $status, int $bytes, string $updated): CallRecording => new CallRecording(1, str_repeat('a', 32), 1, 1, $status, '2026-12/' . str_repeat('b', 32) . '-1.webm', 'audio/webm', $bytes, 1, null, 'openai', $now, null, new DateTimeImmutable($updated));

        self::assertSame('recording', $make('recording', 100, '2026-12-10 11:59:00')->effectiveStatus($now, CallRecording::STALE_SECONDS), 'still arriving');
        self::assertFalse($make('recording', 100, '2026-12-10 11:59:00')->playable($now, CallRecording::STALE_SECONDS));
        self::assertSame('partial', $make('recording', 100, '2026-12-10 11:00:00')->effectiveStatus($now, CallRecording::STALE_SECONDS), 'the page went away: what arrived plays');
        self::assertTrue($make('recording', 100, '2026-12-10 11:00:00')->playable($now, CallRecording::STALE_SECONDS));
        self::assertSame('failed', $make('recording', 0, '2026-12-10 11:00:00')->effectiveStatus($now, CallRecording::STALE_SECONDS), 'nothing arrived');
        self::assertTrue($make('available', 100, '2026-12-10 11:00:00')->playable($now, CallRecording::STALE_SECONDS));
        self::assertFalse($make('failed', 0, '2026-12-10 11:00:00')->playable($now, CallRecording::STALE_SECONDS));
    }
}
