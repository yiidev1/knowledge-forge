<?php

declare(strict_types=1);

namespace App\UserManagement\Infrastructure;

use App\Shared\Infrastructure\Db\DbDateTime;
use App\UserManagement\Domain\ImpersonationAuditRepositoryInterface;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;

use function bin2hex;
use function json_encode;
use function max;
use function mb_substr;
use function random_bytes;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * `impersonation_sessions` and `impersonation_events` (migration M261207140000CreateImpersonationAudit).
 * Insert-and-close only: nothing here ever deletes or rewrites an audit row once it is closed.
 */
final readonly class DbImpersonationAuditRepository implements ImpersonationAuditRepositoryInterface
{
    private const SESSIONS = '{{%impersonation_sessions}}';
    private const EVENTS = '{{%impersonation_events}}';

    public function __construct(private ConnectionInterface $connection) {}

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
        $publicId = bin2hex(random_bytes(16));
        $ts = DbDateTime::format($startedAt);

        $this->connection->createCommand()->insert(self::SESSIONS, [
            'public_id' => $publicId,
            'admin_user_id' => $adminUserId,
            'admin_username' => mb_substr($adminUsername, 0, 190),
            'target_admin_id' => $targetAdminId,
            'target_username' => mb_substr($targetUsername, 0, 150),
            'target_user_type' => $targetUserType,
            'target_status' => mb_substr($targetStatus, 0, 32),
            'started_at' => $ts,
            'start_correlation_id' => self::correlation($correlationId),
            'created_at' => $ts,
            'updated_at' => $ts,
        ])->execute();

        return ['id' => (int) $this->connection->getLastInsertID(), 'publicId' => $publicId];
    }

    public function closeSession(int $sessionId, string $reason, DateTimeImmutable $endedAt, string $correlationId): void
    {
        $ts = DbDateTime::format($endedAt);

        // Conditional on the row still being open: whichever path ends it first writes the reason.
        $this->connection->createCommand(
            'UPDATE ' . self::SESSIONS . ' SET `ended_at` = :ended, `end_reason` = :reason, `end_correlation_id` = :correlation, '
            . '`duration_seconds` = GREATEST(0, TIMESTAMPDIFF(SECOND, `started_at`, :ended2)), `updated_at` = :updated '
            . 'WHERE `id` = :id AND `ended_at` IS NULL',
            [':ended' => $ts, ':ended2' => $ts, ':reason' => $reason, ':correlation' => self::correlation($correlationId), ':updated' => $ts, ':id' => $sessionId],
        )->execute();
    }

    public function recordRefusal(
        int $adminUserId,
        string $adminUsername,
        ?int $targetAdminId,
        string $reason,
        DateTimeImmutable $at,
        string $correlationId,
    ): void {
        $this->connection->createCommand()->insert(self::EVENTS, [
            'session_id' => null,
            'event' => 'refused',
            'admin_user_id' => $adminUserId,
            'admin_username' => mb_substr($adminUsername, 0, 190),
            'target_admin_id' => $targetAdminId !== null && $targetAdminId > 0 ? $targetAdminId : null,
            'reason' => mb_substr($reason, 0, 32),
            'correlation_id' => self::correlation($correlationId),
            'created_at' => DbDateTime::format($at),
        ])->execute();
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
        $this->connection->createCommand()->insert(self::EVENTS, [
            'session_id' => $sessionId,
            'event' => 'action',
            'admin_user_id' => $adminUserId,
            'admin_username' => mb_substr($adminUsername, 0, 190),
            'target_admin_id' => $targetAdminId,
            'http_method' => mb_substr($method, 0, 8),
            'path' => mb_substr($path, 0, 255),
            'route_name' => $routeName === null ? null : mb_substr($routeName, 0, 128),
            'route_arguments' => $routeArguments === [] ? null : json_encode($routeArguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'http_status' => max(0, $httpStatus),
            'correlation_id' => self::correlation($correlationId),
            'created_at' => DbDateTime::format($at),
        ])->execute();
    }

    private static function correlation(string $value): ?string
    {
        return $value === '' ? null : mb_substr($value, 0, 64);
    }
}
