<?php

declare(strict_types=1);

namespace App\Training\Application\Voice;

use App\Shared\Domain\Clock\ClockInterface;
use App\Training\Application\Session\ReadBackCheck;
use App\Training\Application\Prompt\CustomerPrompt;
use App\Training\Application\Session\RealtimeConnector;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_url;
use function preg_replace;
use function rawurlencode;
use function rtrim;
use function sprintf;
use function strtoupper;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * Google Gemini Live as the AI customer's voice — WITHOUT giving the browser the API key or the order.
 *
 * Gemini Live is a stateful WebSocket (16 kHz PCM in, 24 kHz PCM out). Browsers connect to it directly with
 * an EPHEMERAL token that this server creates (`POST /v1beta/auth_tokens`): single use, one minute to open the
 * session, valid for the length of a call. The token carries the whole session setup —
 * `bidiGenerateContentSetup` with an empty field mask — so the setup the browser sends is ignored: the model,
 * the voice, the customer's instructions with the order facts and the tool are fixed here, and the browser
 * never receives them (the same property the OpenAI path has, where this server configures the session).
 *
 * The customer's instructions are Gemini's OWN files (`src/Training/Prompts/Customer/gemini/`, read by
 * {@see CustomerPrompt}); OpenAI has its own, so either can be tuned without touching the other, and only the order
 * facts are shared. Gemini's file adds one section of its own: the Live API has no per-reply instructions, so the
 * panel's three prompts ("Hello?", "are you still there?", the goodbye after a placed order) arrive as short text
 * notes marked "[Phone system: …]", and the read-back is compared by this application (`check_read_back`).
 *
 * Voice activity detection: Gemini's own by default. Its start/end-of-speech sensitivity and the silence that ends
 * a turn can be set per server (`AI_TRAINING_GEMINI_START_SENSITIVITY`, `…_END_SENSITIVITY`, `…_SILENCE_MS`) — only
 * what is set is sent, so an unset value leaves Gemini's default untouched.
 *
 * Tools: `end_call` (NON_BLOCKING; never answered, the page hangs up) and the Gemini-only `check_read_back`
 * (BLOCKING: the customer waits for this application's comparison of the read-back, then answers with it).
 *
 * Thinking: MINIMAL (the default) sends no thinking configuration — the model's fast default mode, which also
 * allows tool response scheduling. LOW/MEDIUM/HIGH are sent as `thinkingLevel`; scheduling is then not allowed.
 *
 * Verified against the official Gemini API documentation (aistudio.google.com/docs/live-api, …/ephemeral-tokens,
 * …/tools, …/models/gemini-4-live) on 2026-12-09.
 */
final readonly class GeminiLiveConnector implements VoiceProviderInterface
{
    public const ID = 'gemini';
    public const INPUT_RATE = 16000;
    public const OUTPUT_RATE = 24000;
    private const WS_PATH = '/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContentConstrained';

    public function __construct(
        private ClientInterface $http,
        private ClockInterface $clock,
        private string $apiKey,
        private string $model = 'gemini-4-live',
        private string $voice = 'Kore',
        private string $language = 'en-US',
        private string $thinkingLevel = 'MINIMAL',
        private string $baseUrl = 'https://generativelanguage.googleapis.com',
        private int $maxCallSeconds = 600,
        private string $webSocketUrl = '',
        private string $startSensitivity = '',
        private string $endSensitivity = '',
        private int $silenceDurationMs = 0,
        private CustomerPrompt $prompts = new CustomerPrompt(),
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Google Gemini';
    }

    public function model(): string
    {
        return $this->model;
    }

    public function voice(): string
    {
        return $this->voice;
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '' && $this->model !== '';
    }

    public function problem(): ?string
    {
        if ($this->apiKey === '') {
            return 'GEMINI_API_KEY is not set on this server.';
        }

        return $this->model === '' ? 'AI_TRAINING_GEMINI_MODEL is empty.' : null;
    }

    public function rejects(string $requestBody): ?string
    {
        return null;
    }

    public function connect(array $scenario, string $model, string $voice, string $requestBody): VoiceConnection
    {
        if ((int) ($scenario['version'] ?? 1) < 2) {
            throw new RuntimeException('This training was created with an earlier customer that Google Gemini cannot voice. Cancel it and start a new training.');
        }

        $now = $this->clock->now();
        $body = [
            'uses' => 1,
            // Long enough for the longest call; the session itself must start within a minute.
            'expireTime' => $now->modify('+' . ($this->maxCallSeconds + 300) . ' seconds')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'newSessionExpireTime' => $now->modify('+60 seconds')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'bidiGenerateContentSetup' => self::setup($scenario, $model, $voice, $this->language, $this->thinkingLevel, self::activityDetection($this->startSensitivity, $this->endSensitivity, $this->silenceDurationMs), $this->prompts),
        ];

        try {
            $response = $this->http->request('POST', rtrim($this->baseUrl, '/') . '/v1beta/auth_tokens', [
                'headers' => ['x-goog-api-key' => $this->apiKey, 'Content-Type' => 'application/json'],
                'body' => json_encode($body, JSON_THROW_ON_ERROR),
                'http_errors' => false,
                'timeout' => 20,
                'connect_timeout' => 8,
            ]);
        } catch (GuzzleException) {
            throw new RuntimeException('Google Gemini could not be reached.');
        }

        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true);
        $token = is_array($decoded) ? ($decoded['name'] ?? null) : null;

        if ($status !== 200 || !is_string($token) || $token === '') {
            throw new RuntimeException(self::refusal($status, is_array($decoded) ? $decoded : []));
        }

        return new VoiceConnection('application/json', json_encode([
            'provider' => self::ID,
            'url' => self::socketUrl($this->baseUrl, $this->webSocketUrl) . '?access_token=' . rawurlencode($token),
            'model' => $model,
            'voice' => $voice,
            'inputRate' => self::INPUT_RATE,
            'outputRate' => self::OUTPUT_RATE,
            // Tool response scheduling (SILENT) exists only in the fast default mode.
            'toolScheduling' => strtoupper($this->thinkingLevel) === 'MINIMAL',
        ], JSON_THROW_ON_ERROR), $this->prompts->version(CustomerPrompt::GEMINI));
    }

    /**
     * The locked session setup (`BidiGenerateContentSetup`): Gemini's customer, the voice, the tools.
     *
     * @param array<string, mixed> $scenario          a version 2 scenario
     * @param array<string, int|string> $activityDetection `automaticActivityDetection`, only what is configured
     *
     * @return array<string, mixed>
     */
    public static function setup(array $scenario, string $model, string $voice, string $language = 'en-US', string $thinkingLevel = 'MINIMAL', array $activityDetection = [], ?CustomerPrompt $prompts = null): array
    {
        $prompts ??= new CustomerPrompt();
        $generation = [
            'responseModalities' => ['AUDIO'],
            'speechConfig' => [
                'voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => $voice]],
                'languageCode' => $language,
            ],
        ];

        $level = strtoupper($thinkingLevel);
        if ($level !== '' && $level !== 'MINIMAL') {
            $generation['thinkingConfig'] = ['thinkingLevel' => $level];
        }

        return [
            'model' => 'models/' . $model,
            'generationConfig' => $generation,
            'systemInstruction' => ['parts' => [['text' => $prompts->system(CustomerPrompt::GEMINI, $scenario)]]],
            'tools' => [[
                'functionDeclarations' => [[
                    'name' => RealtimeConnector::TOOL_END_CALL,
                    'description' => $prompts->endCallDescription(CustomerPrompt::GEMINI),
                    // Works in every thinking mode; the customer has already said goodbye when it calls this.
                    'behavior' => 'NON_BLOCKING',
                    'parameters' => [
                        'type' => 'OBJECT',
                        'properties' => ['reason' => ['type' => 'STRING', 'enum' => ['order_complete', 'employee_asked']]],
                        'required' => ['reason'],
                    ],
                ], [
                    // Gemini only: the read-back is compared by this application (see ReadBackCheck); the customer
                    // waits for the result, then answers the employee with it.
                    'name' => ReadBackCheck::TOOL,
                    'description' => ReadBackCheck::DESCRIPTION,
                    'behavior' => 'BLOCKING',
                    'parameters' => ReadBackCheck::parameters(),
                ], [
                    // A delivery address given in parts: BLOCKING, so the customer really stops after a part — the
                    // page answers once the employee has had time to type (voice.js hands the call over mid-turn). An
                    // employee who speaks first is simply answered: Gemini drops a pending call when new speech comes.
                    'name' => RealtimeConnector::TOOL_WAIT_FOR_TYPING,
                    'description' => $prompts->waitForTypingDescription(CustomerPrompt::GEMINI),
                    'behavior' => 'BLOCKING',
                ]],
            ]],
            'realtimeInputConfig' => ['activityHandling' => 'START_OF_ACTIVITY_INTERRUPTS']
                + ($activityDetection === [] ? [] : ['automaticActivityDetection' => $activityDetection]),
            'inputAudioTranscription' => new \stdClass(),
            'outputAudioTranscription' => new \stdClass(),
        ];
    }

    /**
     * Gemini's automatic voice activity detection, as configured — and only what is configured: start-of-speech
     * sensitivity (LOW = fewer false starts from background noise), end-of-speech sensitivity (LOW = waits longer
     * before deciding the employee has finished) and the silence (ms) that ends a turn. Nothing set: nothing sent,
     * Gemini's defaults apply.
     *
     * @return array<string, int|string>
     */
    public static function activityDetection(string $start = '', string $end = '', int $silenceMs = 0): array
    {
        $start = strtoupper(trim($start));
        $end = strtoupper(trim($end));
        $out = [];

        if ($start === 'LOW' || $start === 'HIGH') {
            $out['startOfSpeechSensitivity'] = 'START_SENSITIVITY_' . $start;
        }
        if ($end === 'LOW' || $end === 'HIGH') {
            $out['endOfSpeechSensitivity'] = 'END_SENSITIVITY_' . $end;
        }
        if ($silenceMs > 0) {
            $out['silenceDurationMs'] = $silenceMs;
        }

        return $out;
    }

    /**
     * The Live WebSocket address for ephemeral tokens: the configured one (an origin gets the documented path; a
     * full URL is used as it is), otherwise derived from the API base (https → wss).
     */
    public static function socketUrl(string $baseUrl, string $configured = ''): string
    {
        $configured = trim($configured);

        if ($configured !== '') {
            $path = (string) parse_url($configured, PHP_URL_PATH);

            return $path === '' || $path === '/' ? self::socketOrigin($configured) . self::WS_PATH : $configured;
        }

        return self::socketOrigin($baseUrl) . self::WS_PATH;
    }

    /** `wss://host[:port]` of an address — what the content-security policy must allow on the training pages. */
    public static function socketOrigin(string $url): string
    {
        $scheme = match (parse_url($url, PHP_URL_SCHEME)) {
            'http', 'ws' => 'ws',
            default => 'wss',
        };
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT);

        return $scheme . '://' . $host . (is_int($port) ? ':' . $port : '');
    }

    /**
     * A refused token request in words a trainee or administrator can act on. Google's error status only —
     * never the request (which carries the key in a header) and never a token.
     *
     * @param array<array-key, mixed> $decoded
     */
    private static function refusal(int $status, array $decoded): string
    {
        $error = $decoded['error'] ?? null;
        $googleStatus = is_array($error) ? ($error['status'] ?? null) : null;
        $reason = is_string($googleStatus) ? (string) preg_replace('/[^A-Z_]/', '', $googleStatus) : '';

        return match (true) {
            $status === 400 => sprintf('Google Gemini refused the session setup (HTTP 400%s). Check AI_TRAINING_GEMINI_MODEL and the voice.', $reason !== '' ? ', ' . $reason : ''),
            $status === 401, $status === 403 => sprintf('Google Gemini refused the API key (HTTP %d%s).', $status, $reason !== '' ? ', ' . $reason : ''),
            $status === 404 => 'Google Gemini does not offer this model to this API key (HTTP 404).',
            $status === 429 => 'Google Gemini is rate-limiting this API key (HTTP 429). Wait a moment and call again.',
            default => sprintf('Google Gemini could not start a session (HTTP %d).', $status),
        };
    }
}
