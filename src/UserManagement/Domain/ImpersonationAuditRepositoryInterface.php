<?php

declare(strict_types=1);

namespace App\UserManagement\Domain;

use DateTimeImmutable;

/**
 * The permanent impersonation audit (`impersonation_sessions`, `impersonation_events`).
 */
interface ImpersonationAuditRepositoryInterface
{
    /**
     * Opens the record of one impersonation.
     *
     * @return array{id: int, publicId: string}
     */
    public function openSession(
        int $adminUserId,
        string $adminUsername,
        int $targetAdminId,
        string $targetUsername,
        string $targetUserType,
        string $targetStatus,
        DateTimeImmutable $startedAt,
        string $correlationId,
    ): array;

    /** Closes it once; a second close of the same row changes nothing. */
    public function closeSession(int $sessionId, string $reason, DateTimeImmutable $endedAt, string $correlationId): void;

    public function recordRefusal(
        int $adminUserId,
        string $adminUsername,
        ?int $targetAdminId,
        string $reason,
        DateTimeImmutable $at,
        string $correlationId,
    ): void;

    /**
     * @param array<string, string> $routeArguments
     */
    public function recordAction(
        int $sessionId,
        int $adminUserId,
        string $adminUsername,
        int $targetAdminId,
        string $method,
        string $path,
        ?string $routeName,
        array $routeArguments,
        int $httpStatus,
        DateTimeImmutable $at,
        string $correlationId,
    ): void;
}
