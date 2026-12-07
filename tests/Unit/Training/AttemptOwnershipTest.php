<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use App\OrderTesting\Domain\InitiatorType;
use App\Training\Application\AttemptOwnership;
use PHPUnit\Framework\TestCase;

/**
 * Agents and trainees are one Order58 account in two roles, so each sees the attempts of the other role —
 * and nothing that belongs to anybody else.
 */
final class AttemptOwnershipTest extends TestCase
{
    public function testATraineeWhoBecameAnAgentStillOwnsTheirTraineeAttempts(): void
    {
        self::assertTrue(AttemptOwnership::owns(InitiatorType::Agent, 193, 'TRAINEE', 193));
        self::assertTrue(AttemptOwnership::owns(InitiatorType::Agent, 193, 'AGENT', 193));
    }

    public function testAnAgentWhoBecameATraineeStillOwnsTheirAgentAttempts(): void
    {
        self::assertTrue(AttemptOwnership::owns(InitiatorType::Trainee, 193, 'AGENT', 193));
        self::assertTrue(AttemptOwnership::owns(InitiatorType::Trainee, 193, 'TRAINEE', 193));
    }

    /** Another account is never one's own, in either role. */
    public function testAnotherAccountIsNeverOwned(): void
    {
        self::assertFalse(AttemptOwnership::owns(InitiatorType::Agent, 193, 'TRAINEE', 194));
        self::assertFalse(AttemptOwnership::owns(InitiatorType::Trainee, 193, 'AGENT', 194));
    }

    /**
     * The Order58 realms never borrow another numbering: an administrator #193 is a different person from
     * Order58 account 193, and an operation user stays their own realm.
     */
    public function testAdministratorsAndOperationUsersAreNotMixedIn(): void
    {
        self::assertFalse(AttemptOwnership::owns(InitiatorType::Agent, 193, 'ADMIN', 193));
        self::assertFalse(AttemptOwnership::owns(InitiatorType::Agent, 193, 'OPERATION', 193));
        self::assertFalse(AttemptOwnership::owns(InitiatorType::Admin, 193, 'AGENT', 193));
        self::assertFalse(AttemptOwnership::owns(InitiatorType::Operation, 193, 'TRAINEE', 193));
        self::assertSame(['ADMIN'], AttemptOwnership::typesFor(InitiatorType::Admin));
        self::assertSame(['OPERATION'], AttemptOwnership::typesFor(InitiatorType::Operation));
        self::assertSame(['AGENT', 'TRAINEE'], AttemptOwnership::typesFor(InitiatorType::Trainee));
    }
}
