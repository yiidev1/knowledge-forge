<?php

declare(strict_types=1);

namespace App\Training\Application\Voice;

use App\Training\Application\Session\RealtimeConnector;

use function str_starts_with;
use function trim;

/**
 * OpenAI Realtime, exactly as before: the browser's WebRTC offer in, OpenAI's SDP answer out
 * ({@see RealtimeConnector}). This class only gives it the common provider shape.
 */
final readonly class OpenAiRealtimeProvider implements VoiceProviderInterface
{
    public const ID = 'openai';

    public function __construct(private RealtimeConnector $connector) {}

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'OpenAI';
    }

    public function model(): string
    {
        return $this->connector->model();
    }

    public function voice(): string
    {
        return $this->connector->voice();
    }

    public function isConfigured(): bool
    {
        return $this->connector->isConfigured();
    }

    public function problem(): ?string
    {
        return $this->isConfigured() ? null : 'OPENAI_API_KEY is not set on this server.';
    }

    public function rejects(string $requestBody): ?string
    {
        return str_starts_with(trim($requestBody), 'v=0') ? null : 'The browser did not send a call offer.';
    }

    public function connect(array $scenario, string $model, string $voice, string $requestBody): VoiceConnection
    {
        $version = (int) ($scenario['version'] ?? 1) >= 2 ? $this->connector->promptVersion() : null;

        return new VoiceConnection('application/sdp', $this->connector->answer($requestBody, $scenario, $model, $voice), $version);
    }
}
