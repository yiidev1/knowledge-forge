<?php

declare(strict_types=1);

namespace App\Training\Application\Voice;

/** What the browser gets back to open its call: an SDP answer (OpenAI) or a JSON description (Gemini). */
final readonly class VoiceConnection
{
    public function __construct(
        public string $contentType,
        public string $body,
    ) {}
}
