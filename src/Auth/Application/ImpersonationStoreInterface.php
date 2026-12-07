<?php

declare(strict_types=1);

namespace App\Auth\Application;

/**
 * Where an administrator's impersonation context lives for the length of the session.
 *
 * Implemented on the server-side session only. The administrator and Order58 identity stores drop this
 * context whenever they store or clear an identity, so a genuine sign-in, a sign-out or a revoked session
 * always ends it — it can never outlive the impersonated identity it belongs to.
 */
interface ImpersonationStoreInterface
{
    public function begin(ImpersonationContext $context): void;

    public function current(): ?ImpersonationContext;

    public function end(): void;
}
