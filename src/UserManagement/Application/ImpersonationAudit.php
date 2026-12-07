<?php

declare(strict_types=1);

namespace App\UserManagement\Application;

use App\Auth\Application\ImpersonationContext;
use App\Shared\Application\Correlation\CorrelationId;
use App\UserManagement\Domain\ImpersonationAuditRepositoryInterface;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Throwable;

use const DATE_ATOM;

/**
 * The impersonation audit trail, written twice:
 *
 *  - **permanently**, to `impersonation_sessions` (one row per impersonation: who, as whom, the user's type
 *    and status, start, end, duration, how it ended) and `impersonation_events` (refused starts, and every
 *    state-changing request made while impersonating, with its route and the ids it acted on);
 *  - **and** to the application log (category `kf.impersonation`, `runtime/logs/app.log` on the web tier),
 *    kept as a second, greppable record for debugging. Each log line carries the session's `public_id`.
 *
 * Opening the session row is the one write that must succeed: if it cannot be recorded, the impersonation
 * does not start ({@see opened()} throws and the service refuses). Every other write is best effort — a
 * failure is logged and never blocks Return to Admin, a sign-out or the user's own request.
 *
 * Never a password, token, session id, request body or query string.
 */
final readonly class ImpersonationAudit
{
    private const CATEGORY = 'kf.impersonation';

    public function __construct(
        private LoggerInterface $logger,
        private CorrelationId $correlationId,
        private ImpersonationAuditRepositoryInterface $records,
    ) {}

    /**
     * Records the start of an impersonation. Throws when it cannot be recorded, so that nothing starts
     * unaudited.
     *
     * @return array{id: int, publicId: string}
     */
    public function opened(
        int $adminId,
        string $adminUsername,
        int $targetAdminId,
        string $targetUsername,
        string $targetUserType,
        string $targetStatus,
        DateTimeImmutable $startedAt,
    ): array {
        return $this->records->openSession(
            $adminId,
            $adminUsername,
            $targetAdminId,
            $targetUsername,
            $targetUserType,
            $targetStatus,
            $startedAt,
            $this->correlationId->value(),
        );
    }

    public function started(ImpersonationContext $context): void
    {
        $this->logger->info('impersonation started', $this->of($context) + [
            'event' => 'impersonation.started',
            'started_at' => $context->startedAt->format(DATE_ATOM),
        ]);
    }

    /** A refused start: who asked, for which id, and why — nothing Order58 returned beyond that. */
    public function refused(int $adminId, string $adminUsername, int $targetAdminId, string $reason, DateTimeImmutable $at): void
    {
        $this->logger->warning('impersonation refused', [
            'category' => self::CATEGORY,
            'event' => 'impersonation.refused',
            'admin_id' => $adminId,
            'admin_username' => $adminUsername,
            'target_admin_id' => $targetAdminId,
            'reason' => $reason,
            'correlation_id' => $this->correlationId->value(),
        ]);

        $this->bestEffort('refusal', fn() => $this->records->recordRefusal(
            $adminId,
            $adminUsername,
            $targetAdminId,
            $reason,
            $at,
            $this->correlationId->value(),
        ));
    }

    /** `returned`, `expired`, `session_cleared` (sign-out, revocation, another sign-in), `admin_invalid`, `session_mismatch`. */
    public function ended(ImpersonationContext $context, string $reason, DateTimeImmutable $now): void
    {
        $this->logger->info('impersonation ended', $this->of($context) + [
            'event' => 'impersonation.ended',
            'reason' => $reason,
            'started_at' => $context->startedAt->format(DATE_ATOM),
            'ended_at' => $now->format(DATE_ATOM),
            'duration_seconds' => $now->getTimestamp() - $context->startedAt->getTimestamp(),
        ]);

        if ($context->sessionId > 0) {
            $this->bestEffort('end', fn() => $this->records->closeSession($context->sessionId, $reason, $now, $this->correlationId->value()));
        }
    }

    /**
     * A state-changing request made while impersonating: method, path, route and its arguments (the ids it
     * acted on) and the outcome, with both identities.
     *
     * @param array<string, string> $routeArguments
     */
    public function action(
        ImpersonationContext $context,
        string $method,
        string $path,
        ?string $routeName,
        array $routeArguments,
        int $status,
        DateTimeImmutable $at,
    ): void {
        $this->logger->info('impersonation action', $this->of($context) + [
            'event' => 'impersonation.action',
            'method' => $method,
            'path' => $path,
            'route' => $routeName ?? '',
            'status' => $status,
        ]);

        if ($context->sessionId > 0) {
            $this->bestEffort('action', fn() => $this->records->recordAction(
                $context->sessionId,
                $context->adminId,
                $context->adminUsername,
                $context->targetAdminId,
                $method,
                $path,
                $routeName,
                $routeArguments,
                $status,
                $at,
                $this->correlationId->value(),
            ));
        }
    }

    /** @param callable(): void $write */
    private function bestEffort(string $what, callable $write): void
    {
        try {
            $write();
        } catch (Throwable $e) {
            $this->logger->error('impersonation audit write failed', [
                'category' => self::CATEGORY,
                'event' => 'impersonation.audit_failed',
                'reason' => $what,
                'error_message' => $e->getMessage(),
                'correlation_id' => $this->correlationId->value(),
            ]);
        }
    }

    /** @return array<string, int|string> */
    private function of(ImpersonationContext $context): array
    {
        return [
            'category' => self::CATEGORY,
            'impersonation_id' => $context->publicId,
            'admin_id' => $context->adminId,
            'admin_username' => $context->adminUsername,
            'target_admin_id' => $context->targetAdminId,
            'target_username' => $context->targetUsername,
            'target_user_type' => $context->targetUserType,
            'target_status' => $context->targetStatus,
            'correlation_id' => $this->correlationId->value(),
        ];
    }
}
