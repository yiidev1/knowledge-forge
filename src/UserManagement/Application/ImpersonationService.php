<?php

declare(strict_types=1);

namespace App\UserManagement\Application;

use App\Agent\Domain\AgentIdentity;
use App\Agent\Domain\AgentIdentityStoreInterface;
use App\Agent\Domain\Order58Role;
use App\Auth\Application\AdminIdentityStoreInterface;
use App\Auth\Application\ImpersonationContext;
use App\Auth\Application\ImpersonationStoreInterface;
use App\Auth\Domain\AdminUser;
use App\Auth\Domain\AdminUserRepositoryInterface;
use App\Order58\Contract\Exception\Order58Exception;
use App\Order58\Contract\Order58ClientInterface;
use App\Shared\Domain\Clock\ClockInterface;
use DateTimeImmutable;
use Throwable;

/**
 * "Login as User": an administrator acting as one Order58 agent, operation user or trainee, and back.
 *
 * ## Not a sign-in
 *
 * No password is asked for or checked and neither login service is used, so the user's
 * `agent_login_activity` row (count, first/last sign-in, type) is untouched and the administrator's own
 * `last_login_at` is not moved by returning. The Order58 sign-in and its fallback are not involved at all.
 *
 * ## Who may be acted as — asked of Order58 at that moment
 *
 * The account is read from the Integration API (`GET /agents/{admin_id}`) when the button is pressed: it
 * must exist, carry the id asked for, and be an admitted type (agent, operation, trainee — the same
 * case-sensitive allow-list as sign-in). Its **status is recorded, not required**: an administrator may act
 * as an active, inactive or disabled account (the user's own sign-in still refuses the last two; nothing
 * here changes the account in Order58). The local `order58_agents` directory and anything the browser sent
 * are never the authority. If Order58 cannot be asked, or the start cannot be audited, nothing happens.
 *
 * ## The session switch
 *
 * The administrator's id leaves the active session (`kf.admin_id` is removed — every administrator gate is
 * then shut, including in other tabs), the user's identity is stored exactly as a sign-in would store it,
 * and the context needed to come back is kept beside it, server-side. Both steps regenerate the session id.
 * Returning reverses it — only while the context is intact, matches the session's identity, is within its
 * time limit, and the administrator account is still active.
 */
final readonly class ImpersonationService
{
    public function __construct(
        private Order58ClientInterface $order58,
        private AdminIdentityStoreInterface $adminSession,
        private AgentIdentityStoreInterface $order58Session,
        private ImpersonationStoreInterface $impersonation,
        private AdminUserRepositoryInterface $admins,
        private ImpersonationAudit $audit,
        private ImpersonationSettings $settings,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array<string, string> $returnParams the User Management filters to come back to, already validated
     */
    public function start(AdminUser $admin, int $targetAdminId, array $returnParams = []): ImpersonationOutcome
    {
        $refuse = function (string $reason, string $message) use ($admin, $targetAdminId): ImpersonationOutcome {
            $this->audit->refused($admin->id(), $admin->username(), $targetAdminId, $reason, $this->clock->now());

            return ImpersonationOutcome::refused($reason, $message);
        };

        // Unreachable through the administrator gate (the admin id is not in the session while impersonating),
        // and checked anyway so this service is correct on its own terms.
        if ($this->impersonation->current() !== null || $this->adminSession->currentId() !== $admin->id()) {
            return $refuse('already_impersonating', 'Return to your administrator account before logging in as another user.');
        }

        if ($targetAdminId <= 0) {
            return $refuse('invalid_id', 'That is not a valid Order58 user ID.');
        }

        try {
            $account = $this->order58->getAgent($targetAdminId);
        } catch (Order58Exception $e) {
            if ($e->details()->httpStatus === 404) {
                return $refuse('not_found', 'Order58 has no user with that ID.');
            }

            return $refuse('order58_unavailable', 'Order58 could not confirm this account just now, so you were not logged in as the user. Try again in a moment.');
        }

        if ($account->adminId !== $targetAdminId) {
            return $refuse('id_mismatch', 'Order58 answered for a different account, so you were not logged in as the user.');
        }

        $role = Order58Role::fromUserType($account->userType);

        if ($role === null) {
            return $refuse('unsupported_type', 'Only agents, operation users and trainees can be logged in as.');
        }

        $identity = AgentIdentity::fromAgent($account);
        $startedAt = $this->clock->now();

        // Recorded before anything switches: an impersonation that cannot be audited does not happen.
        try {
            $record = $this->audit->opened(
                $admin->id(),
                $admin->username(),
                $identity->adminId,
                $identity->username,
                $identity->userType,
                $identity->status,
                $startedAt,
            );
        } catch (Throwable) {
            return $refuse('audit_unavailable', 'The audit record could not be written, so you were not logged in as the user. Try again in a moment.');
        }

        $context = new ImpersonationContext(
            adminId: $admin->id(),
            adminUsername: $admin->username(),
            targetAdminId: $identity->adminId,
            targetUsername: $identity->username,
            targetUserType: $identity->userType,
            startedAt: $startedAt,
            returnParams: $returnParams,
            sessionId: $record['id'],
            publicId: $record['publicId'],
            targetStatus: $identity->status,
        );

        // Administrator out (regenerates the session id), the user in (regenerates again), then the way back.
        $this->adminSession->clear();
        $this->order58Session->store($identity);
        $this->impersonation->begin($context);
        $this->audit->started($context);

        return ImpersonationOutcome::started($role, $identity->username, $identity->status);
    }

    /** Return to Admin. */
    public function stop(): ImpersonationOutcome
    {
        $context = $this->impersonation->current();

        if ($context === null) {
            return ImpersonationOutcome::notImpersonating();
        }

        $now = $this->clock->now();
        $reason = $this->invalidReason($context, $now);
        $admin = $reason === null ? $this->admins->findById($context->adminId) : null;

        if ($reason === null && ($admin === null || !$admin->isActive())) {
            $reason = 'admin_invalid';
        }

        // The user out — this also drops the context and regenerates the session id — whatever happens next.
        $this->order58Session->clear();

        if ($reason !== null || $admin === null) {
            $this->audit->ended($context, $reason ?? 'admin_invalid', $now);

            return ImpersonationOutcome::signInAgain($reason ?? 'admin_invalid');
        }

        $this->adminSession->store($admin->id());
        $this->audit->ended($context, 'returned', $now);

        return ImpersonationOutcome::restored($context->returnParams);
    }

    /**
     * Why this context must not be honoured, or null when it may.
     *
     * Honoured only while the administrator's id is out of the session, the session's Order58 identity is the
     * one this context was created for, and the time limit has not passed.
     */
    public function invalidReason(ImpersonationContext $context, DateTimeImmutable $now): ?string
    {
        $identity = $this->order58Session->current();

        if ($this->adminSession->currentId() !== null || $identity === null
            || $identity->adminId !== $context->targetAdminId || $identity->username !== $context->targetUsername) {
            return 'session_mismatch';
        }

        if ($context->hasExpired($now, $this->settings->maxMinutes)) {
            return 'expired';
        }

        return null;
    }

    public function maxMinutes(): int
    {
        return $this->settings->maxMinutes;
    }
}
