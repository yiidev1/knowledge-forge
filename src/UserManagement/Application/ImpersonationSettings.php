<?php

declare(strict_types=1);

namespace App\UserManagement\Application;

/** How long an administrator may act as an Order58 user (`AUTH_IMPERSONATION_MAX_MINUTES`, default 60). */
final readonly class ImpersonationSettings
{
    public function __construct(public int $maxMinutes = 60) {}
}
