<?php

declare(strict_types=1);

namespace App\Training\Client;

use RuntimeException;

use function sprintf;

/**
 * Why an Original Order request produced nothing usable.
 *
 * The message is this application's own sentence: never the provider's body, never the request URL. The
 * kind decides what the runner does next — wait and retry, or stop.
 */
final class OriginalOrderApiFailed extends RuntimeException
{
    public const NOT_CONFIGURED = 'not-configured';
    public const UNREACHABLE = 'unreachable';
    public const AUTH = 'auth';
    public const RATE_LIMITED = 'rate-limited';
    public const SERVER_ERROR = 'server-error';
    public const REFUSED = 'refused';
    public const MALFORMED = 'malformed';
    public const TOO_LARGE = 'too-large';

    private function __construct(
        public readonly string $kind,
        string $message,
        public readonly ?int $status = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message);
    }

    public static function notConfigured(string $problems): self
    {
        return new self(self::NOT_CONFIGURED, 'Original Order synchronisation is not configured. ' . $problems);
    }

    public static function unreachable(): self
    {
        return new self(self::UNREACHABLE, 'Order58 could not be reached in time.');
    }

    public static function fromStatus(int $status, ?int $retryAfterSeconds): self
    {
        return match (true) {
            $status === 401, $status === 403 => new self(
                self::AUTH,
                sprintf('Order58 refused the credential (HTTP %d). Check ORDER58_ORDERS_API_TOKEN.', $status),
                $status,
            ),
            $status === 429 => new self(
                self::RATE_LIMITED,
                'Order58 asked for fewer requests. The job will continue after a pause.',
                $status,
                $retryAfterSeconds,
            ),
            $status >= 500 => new self(self::SERVER_ERROR, sprintf('Order58 returned a server error (HTTP %d).', $status), $status),
            default => new self(self::REFUSED, sprintf('Order58 refused the request (HTTP %d).', $status), $status),
        };
    }

    public static function malformed(string $why): self
    {
        return new self(self::MALFORMED, 'Order58 returned an answer this application cannot read: ' . $why . '.');
    }

    public static function tooLarge(int $limit): self
    {
        return new self(self::TOO_LARGE, sprintf('Order58 returned more than %d bytes; nothing was imported.', $limit));
    }

    /** Worth asking again later: the provider was busy or unreachable, not wrong. */
    public function isTransient(): bool
    {
        return $this->kind === self::UNREACHABLE || $this->kind === self::RATE_LIMITED || $this->kind === self::SERVER_ERROR;
    }
}
