<?php

declare(strict_types=1);

namespace App\Training\Application\Voice;

/**
 * What the browser gets back to open its call: an SDP answer (OpenAI) or a JSON description (Gemini) — and, for
 * this server only, the version of the customer instructions the call was given (saved with the call).
 */
final readonly class VoiceConnection
{
    public function __construct(
        public string $contentType,
        public string $body,
        public ?string $promptVersion = null,
    ) {}
}
