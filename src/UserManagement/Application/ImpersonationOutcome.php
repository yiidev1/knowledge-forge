<?php

declare(strict_types=1);

namespace App\UserManagement\Application;

use App\Agent\Domain\Order58Role;

/**
 * What a start or stop came to. A refusal carries a fixed reason code (for the audit log) and the sentence
 * the administrator reads; neither ever carries anything Order58 returned.
 */
final readonly class ImpersonationOutcome
{
    public const STARTED = 'started';
    public const RESTORED = 'restored';
    public const REFUSED = 'refused';
    public const NOT_IMPERSONATING = 'not_impersonating';
    public const SIGN_IN_AGAIN = 'sign_in_again';

    /**
     * @param array<string, string> $returnParams
     */
    private function __construct(
        public string $kind,
        public ?string $reason = null,
        public string $message = '',
        public ?Order58Role $role = null,
        public string $username = '',
        public array $returnParams = [],
        public string $status = '',
    ) {}

    public static function started(Order58Role $role, string $username, string $status = ''): self
    {
        return new self(self::STARTED, role: $role, username: $username, status: $status);
    }

    public static function refused(string $reason, string $message): self
    {
        return new self(self::REFUSED, $reason, $message);
    }

    /** @param array<string, string> $returnParams */
    public static function restored(array $returnParams): self
    {
        return new self(self::RESTORED, returnParams: $returnParams);
    }

    public static function notImpersonating(): self
    {
        return new self(self::NOT_IMPERSONATING);
    }

    public static function signInAgain(string $reason): self
    {
        return new self(self::SIGN_IN_AGAIN, $reason);
    }

    public function is(string $kind): bool
    {
        return $this->kind === $kind;
    }
}
