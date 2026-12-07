<?php

declare(strict_types=1);

namespace App\Auth\Application;

use DateTimeImmutable;

/**
 * The impersonation in force for this request, if any — what the layouts read to draw the banner.
 *
 * Filled by {@see \App\UserManagement\Web\ImpersonationMiddleware} only after it has checked the context
 * against the session's Order58 identity and its time limit, so a layout never shows a banner (or a Return
 * to Admin button) for a context that would not be honoured. Request-scoped like {@see CurrentAdmin}.
 */
final class CurrentImpersonation
{
    private ?ImpersonationContext $context = null;
    private ?DateTimeImmutable $expiresAt = null;
    private string $endsAtLabel = '';

    /** @param string $endsAtLabel the time limit, already in the application timezone, for the banner */
    public function set(ImpersonationContext $context, DateTimeImmutable $expiresAt, string $endsAtLabel = ''): void
    {
        $this->context = $context;
        $this->expiresAt = $expiresAt;
        $this->endsAtLabel = $endsAtLabel;
    }

    public function isActive(): bool
    {
        return $this->context !== null;
    }

    /**
     * Whether this request is a checked administrator impersonation of exactly this Order58 account.
     *
     * The one exception the Practice Orders and Order Testing gates make: for such a session the role comes
     * from the session identity, which Order58 itself verified when the impersonation began, instead of from
     * the local directory's status — so an administrator may act as an inactive or disabled account. Never
     * true for a genuine sign-in: those sessions carry no context.
     */
    public function covers(int $order58AdminId): bool
    {
        return $this->context !== null && $this->context->targetAdminId === $order58AdminId;
    }

    public function context(): ?ImpersonationContext
    {
        return $this->context;
    }

    public function expiresAt(): ?DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function endsAtLabel(): string
    {
        return $this->endsAtLabel;
    }
}
