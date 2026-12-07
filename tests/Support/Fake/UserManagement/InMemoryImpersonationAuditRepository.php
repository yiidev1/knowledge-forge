<?php

declare(strict_types=1);

namespace App\Tests\Support\Fake\UserManagement;

use App\UserManagement\Domain\ImpersonationAuditRepositoryInterface;
use DateTimeImmutable;
use RuntimeException;

/** The impersonation audit in memory, for unit tests. `$failOpen` plays a database that cannot be written. */
final class InMemoryImpersonationAuditRepository implements ImpersonationAuditRepositoryInterface
{
    /** @var array<int, array<string, mixed>> */
    public array $sessions = [];

    /** @var list<array<string, mixed>> */
    public array $events = [];

    public bool $failOpen = false;

    public function openSession(
        int $adminUserId,
        string $adminUsername,
        int $targetAdminId,
        string $targetUsername,
        string $targetUserType,
        string $targetStatus,
        DateTimeImmutable $startedAt,
        string $correlationId,
    ): array {
        if ($this->failOpen) {
            throw new RuntimeException('audit table unavailable');
        }

        $id = count($this->sessions) + 1;
        $publicId = str_pad((string) $id, 32, '0', STR_PAD_LEFT);
        $this->sessions[$id] = [
            'public_id' => $publicId,
            'admin_user_id' => $adminUserId,
            'admin_username' => $adminUsername,
            'target_admin_id' => $targetAdminId,
            'target_username' => $targetUsername,
            'target_user_type' => $targetUserType,
            'target_status' => $targetStatus,
            'started_at' => $startedAt,
            'ended_at' => null,
            'end_reason' => null,
            'duration_seconds' => null,
        ];

        return ['id' => $id, 'publicId' => $publicId];
    }

    public function closeSession(int $sessionId, string $reason, DateTimeImmutable $endedAt, string $correlationId): void
    {
        if (!isset($this->sessions[$sessionId]) || $this->sessions[$sessionId]['ended_at'] !== null) {
            return;
        }

        /** @var DateTimeImmutable $started */
        $started = $this->sessions[$sessionId]['started_at'];
        $this->sessions[$sessionId]['ended_at'] = $endedAt;
        $this->sessions[$sessionId]['end_reason'] = $reason;
        $this->sessions[$sessionId]['duration_seconds'] = max(0, $endedAt->getTimestamp() - $started->getTimestamp());
    }

    public function recordRefusal(int $adminUserId, string $adminUsername, ?int $targetAdminId, string $reason, DateTimeImmutable $at, string $correlationId): void
    {
        $this->events[] = ['event' => 'refused', 'admin_user_id' => $adminUserId, 'target_admin_id' => $targetAdminId, 'reason' => $reason];
    }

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
    ): void {
        $this->events[] = ['event' => 'action', 'session_id' => $sessionId, 'route_name' => $routeName, 'route_arguments' => $routeArguments, 'path' => $path];
    }
}
