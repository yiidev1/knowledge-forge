<?php

declare(strict_types=1);

namespace App\Shared\Application\Impersonation;

/**
 * Whether this request is an administrator acting as an Order58 user, and under which audited impersonation
 * (`impersonation_sessions.id`).
 *
 * In the shared kernel on purpose: the repositories that write activity rows (`ai_training_attempts`,
 * `order_testing_attempts`) live in modules that may not name the administrator module, and they only need
 * the number to stamp `impersonation_session_id` on a row created during an impersonation — which is what
 * keeps an administrator-assisted attempt distinguishable from one the user made themselves.
 *
 * Filled by the impersonation middleware only after it has checked the context against the session; empty
 * (null) for every other request and in the console. Request-scoped like `CurrentActor`.
 */
final class ImpersonationMarker
{
    private ?int $sessionId = null;

    public function set(int $sessionId): void
    {
        $this->sessionId = $sessionId > 0 ? $sessionId : null;
    }

    /** `impersonation_sessions.id`, or null when nobody is impersonating. */
    public function sessionId(): ?int
    {
        return $this->sessionId;
    }
}
