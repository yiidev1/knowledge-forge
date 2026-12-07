<?php

declare(strict_types=1);

namespace App\Auth\Application;

use DateTimeImmutable;
use DateTimeZone;

use function is_array;
use function is_int;
use function is_string;

/**
 * An administrator acting as one Order58 user — kept only in the server-side session, never sent to the
 * browser.
 *
 * It holds what is needed to put the administrator back (their `admin_users.id`), what the banner and the
 * audit show (both usernames, the user's role and the status Order58 reported), when it began, which
 * `impersonation_sessions` row records it, and the User Management filters to return to. It holds no
 * password, token or session id. While it exists the administrator's own id is NOT in the active session
 * (`kf.admin_id` is removed), which is what keeps every administrator gate shut.
 */
final readonly class ImpersonationContext
{
    /**
     * @param array<string, string> $returnParams User Management filters, already validated
     * @param int                   $sessionId    `impersonation_sessions.id`
     * @param string                $publicId     `impersonation_sessions.public_id`, also in the log lines
     */
    public function __construct(
        public int $adminId,
        public string $adminUsername,
        public int $targetAdminId,
        public string $targetUsername,
        public string $targetUserType,
        public DateTimeImmutable $startedAt,
        public array $returnParams = [],
        public int $sessionId = 0,
        public string $publicId = '',
        public string $targetStatus = '',
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'admin_id' => $this->adminId,
            'admin_username' => $this->adminUsername,
            'target_admin_id' => $this->targetAdminId,
            'target_username' => $this->targetUsername,
            'target_user_type' => $this->targetUserType,
            'started_at' => $this->startedAt->getTimestamp(),
            'return_params' => $this->returnParams,
            'session_id' => $this->sessionId,
            'public_id' => $this->publicId,
            'target_status' => $this->targetStatus,
        ];
    }

    /**
     * Null for anything malformed, which every caller treats as "not impersonating".
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $adminId = $data['admin_id'] ?? null;
        $adminUsername = $data['admin_username'] ?? null;
        $targetId = $data['target_admin_id'] ?? null;
        $targetUsername = $data['target_username'] ?? null;
        $targetType = $data['target_user_type'] ?? null;
        $startedAt = $data['started_at'] ?? null;

        if (!is_int($adminId) || $adminId <= 0 || !is_int($targetId) || $targetId <= 0 || !is_int($startedAt)
            || !is_string($adminUsername) || !is_string($targetUsername) || $targetUsername === '' || !is_string($targetType)) {
            return null;
        }

        $return = [];
        $rawReturn = $data['return_params'] ?? [];

        foreach (is_array($rawReturn) ? $rawReturn : [] as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $return[$key] = $value;
            }
        }

        $sessionId = $data['session_id'] ?? 0;
        $publicId = $data['public_id'] ?? '';
        $targetStatus = $data['target_status'] ?? '';

        return new self(
            $adminId,
            $adminUsername,
            $targetId,
            $targetUsername,
            $targetType,
            (new DateTimeImmutable('@' . $startedAt))->setTimezone(new DateTimeZone('UTC')),
            $return,
            is_int($sessionId) ? $sessionId : 0,
            is_string($publicId) ? $publicId : '',
            is_string($targetStatus) ? $targetStatus : '',
        );
    }

    public function expiresAt(int $maxMinutes): DateTimeImmutable
    {
        return $this->startedAt->modify('+' . $maxMinutes . ' minutes');
    }

    public function hasExpired(DateTimeImmutable $now, int $maxMinutes): bool
    {
        return $now >= $this->expiresAt($maxMinutes);
    }
}
