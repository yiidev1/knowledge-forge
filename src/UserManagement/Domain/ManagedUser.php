<?php

declare(strict_types=1);

namespace App\UserManagement\Domain;

use App\Agent\Domain\Order58Role;
use DateTimeImmutable;

/**
 * One row of User Management: an Order58 agent, operation user or trainee as the local directory last saw
 * them, with their Knowledge Forge sign-in history (none for somebody who never signed in).
 *
 * The status shown here is the directory's. Whether the account may be impersonated right now is decided
 * by Order58 at the moment "Login as User" is pressed, never by this row.
 */
final readonly class ManagedUser
{
    public function __construct(
        public int $adminId,
        public string $username,
        public string $displayName,
        public string $userType,
        public string $status,
        public ?DateTimeImmutable $firstLoginAt,
        public ?DateTimeImmutable $lastLoginAt,
        public int $loginCount,
    ) {}

    public function role(): ?Order58Role
    {
        return Order58Role::fromUserType($this->userType);
    }

    /**
     * Whether to offer the button: every agent, operation user and trainee, whatever the directory's status
     * (an administrator may act as an inactive or disabled account). The server re-reads the account from
     * Order58 when it is pressed and refuses an unknown or unsupported one.
     */
    public function offersImpersonation(): bool
    {
        return $this->role() !== null;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'active' => 'Active',
            'inactive' => 'Inactive',
            'disable' => 'Disabled',
            default => $this->status === '' ? 'Unknown' : $this->status,
        };
    }

    public function statusBadge(): string
    {
        return match ($this->status) {
            'active' => 'badge--success',
            'inactive' => 'badge--warning',
            'disable' => 'badge--error',
            default => 'badge--muted',
        };
    }
}
