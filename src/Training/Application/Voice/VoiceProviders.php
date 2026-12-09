<?php

declare(strict_types=1);

namespace App\Training\Application\Voice;

use App\Training\Domain\TrainingAttempt;

/**
 * The AI voice providers this server knows, in display order, and which one is the default (OpenAI).
 *
 * The one place a provider id is turned into a provider: the attempt's stored id for its calls, a person's
 * preference for their next attempt. An unknown id resolves to nothing — never silently to another provider,
 * which would invalidate a comparison between them.
 */
final readonly class VoiceProviders
{
    /** @var array<string, VoiceProviderInterface> */
    private array $providers;

    /** @param list<VoiceProviderInterface> $providers the first one is the default */
    public function __construct(array $providers)
    {
        $byId = [];
        foreach ($providers as $provider) {
            $byId[$provider->id()] = $provider;
        }
        $this->providers = $byId;
    }

    /** @return list<VoiceProviderInterface> */
    public function all(): array
    {
        return array_values($this->providers);
    }

    public function get(string $id): ?VoiceProviderInterface
    {
        return $this->providers[$id] ?? null;
    }

    public function default(): VoiceProviderInterface
    {
        $first = array_key_first($this->providers);

        return $this->providers[$first ?? throw new \LogicException('No voice provider is registered.')];
    }

    /** The provider an attempt's calls use: its own stored provider, whatever the current setting says. */
    public function forAttempt(TrainingAttempt $attempt): ?VoiceProviderInterface
    {
        return $this->get($attempt->aiProvider);
    }

    /** The person's choice when it names a known provider, otherwise the default. */
    public function preferred(?string $id): VoiceProviderInterface
    {
        return ($id !== null ? $this->get($id) : null) ?? $this->default();
    }
}
