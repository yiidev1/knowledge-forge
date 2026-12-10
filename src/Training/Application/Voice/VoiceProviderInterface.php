<?php

declare(strict_types=1);

namespace App\Training\Application\Voice;

use RuntimeException;

/**
 * One AI voice provider for the AI customer (the human trainee is the restaurant employee).
 *
 * Every provider voices the SAME customer: the scenario taken from the original order (one shared facts block,
 * {@see \App\Training\Application\Prompt\CustomerFacts}) and the same business rules — each written in that
 * provider's OWN instructions file ({@see \App\Training\Application\Prompt\CustomerPrompt}), so one can be tuned
 * without changing the other. Otherwise what differs is how the browser reaches the provider. The long-lived credential never leaves this server: a provider
 * either exchanges the browser's call offer itself (OpenAI, WebRTC) or hands the browser a short-lived,
 * locked token (Gemini, WebSocket).
 */
interface VoiceProviderInterface
{
    /** Stable id, stored on the attempt and in the preference: 'openai' | 'gemini'. */
    public function id(): string;

    public function label(): string;

    /** The configured model and voice — what a NEW attempt records. */
    public function model(): string;

    public function voice(): string;

    /** Local configuration only (a key is set); never asks the provider. */
    public function isConfigured(): bool;

    /** Why it is not configured, in words an administrator can act on (never a secret); null when it is. */
    public function problem(): ?string;

    /** Why this connect request cannot be used (e.g. no WebRTC offer), or null when it can. Checked before any paid request. */
    public function rejects(string $requestBody): ?string;

    /**
     * Start one call of an attempt with the provider.
     *
     * @param array<string, mixed> $scenario the attempt's own customer
     * @param string               $model    the attempt's own model
     * @param string               $voice    the attempt's own voice
     * @param string               $requestBody what the browser sent (the WebRTC offer for OpenAI)
     *
     * @throws RuntimeException with a message safe to show (no key, no token)
     */
    public function connect(array $scenario, string $model, string $voice, string $requestBody): VoiceConnection;
}
