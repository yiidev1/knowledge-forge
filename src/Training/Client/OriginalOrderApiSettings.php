<?php

declare(strict_types=1);

namespace App\Training\Client;

use SensitiveParameter;

use function parse_url;
use function preg_replace;
use function str_starts_with;

/**
 * Where the Original Order endpoints are and how to call them — read from the existing
 * `ORDER58_ORDERS_*` configuration, never a second copy of it.
 *
 * The item URL defaults to the list URL's own host at `/api/order-item-data/list`, the provider's
 * sibling endpoint, so one setting moves both.
 */
final readonly class OriginalOrderApiSettings
{
    public string $itemsUrl;

    public function __construct(
        public string $listUrl,
        #[SensitiveParameter]
        private string $token,
        string $itemsUrl,
        public int $connectTimeoutSeconds,
        public int $timeoutSeconds,
        public int $maxResponseBytes,
    ) {
        $this->itemsUrl = $itemsUrl !== '' ? $itemsUrl : self::derivedItemsUrl($listUrl);
    }

    public function isUsable(): bool
    {
        return $this->problems() === [];
    }

    /** @return list<string> what is missing, by setting name — never a value */
    public function problems(): array
    {
        $problems = [];

        if (!str_starts_with($this->listUrl, 'https://')) {
            $problems[] = 'ORDER58_ORDERS_API_URL must be set to an https:// address.';
        }

        if (!str_starts_with($this->itemsUrl, 'https://')) {
            $problems[] = 'ORDER58_ITEM_API_URL could not be worked out; set it to an https:// address.';
        }

        if ($this->token === '') {
            $problems[] = 'ORDER58_ORDERS_API_TOKEN is not set.';
        }

        return $problems;
    }

    /** The single place the token is revealed: the Authorization header. */
    public function authorizationHeader(): string
    {
        return 'Bearer ' . $this->token;
    }

    private static function derivedItemsUrl(string $listUrl): string
    {
        $scheme = parse_url($listUrl, PHP_URL_SCHEME);
        $host = parse_url($listUrl, PHP_URL_HOST);

        if ($scheme !== 'https' || !is_string($host) || $host === '') {
            return '';
        }

        $port = parse_url($listUrl, PHP_URL_PORT);

        return (string) preg_replace('#/+$#', '', 'https://' . $host . (is_int($port) ? ':' . $port : ''))
            . '/api/order-item-data/list';
    }
}
