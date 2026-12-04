<?php

declare(strict_types=1);

namespace App\Training\Domain;

/**
 * Whether one order can open a Practice Order now, and — when it cannot — the reason, in words a
 * trainer can act on.
 */
final readonly class Readiness
{
    private function __construct(
        public ?string $url,
        public string $reason,
    ) {}

    public static function ready(string $url): self
    {
        return new self($url, 'Ready');
    }

    public static function notReady(string $reason): self
    {
        return new self(null, $reason);
    }

    public function isReady(): bool
    {
        return $this->url !== null;
    }
}
