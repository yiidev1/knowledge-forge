<?php

declare(strict_types=1);

namespace App\Training\Application\Session;

use App\Training\Application\Prompt\CustomerPrompt;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function rtrim;
use function sprintf;

use const JSON_THROW_ON_ERROR;

/**
 * Connects the trainee's browser to an OpenAI Realtime voice session — WITHOUT giving the browser any
 * credential and without ever sending it the customer's order.
 *
 * The server mints a short-lived client secret for a session it configures itself (voice, turn
 * detection, tools, instructions), then exchanges the browser's WebRTC offer with OpenAI using that
 * secret and hands back only the SDP answer. Audio then flows browser ⇄ OpenAI directly.
 *
 * ## Version 2 scenarios (every attempt created from 2026-12-07)
 *
 * The session is configured ONCE with the whole customer: the original order's items (each with its own
 * choices), order type, name, phone, delivery address, payment method and order note — exactly what
 * {@see ExpectedOrderReader} took from the stored order, nothing invented. Holding it in the session
 * removes the per-item tool round trip through this server (0.6–1.7 s on every item in the measured
 * baseline) and lets the customer answer any question at once; the instructions still make it order one
 * item at a time, like a person. The only tool is `end_call`, the structured "the call is over" signal.
 * The customer's instructions and the `end_call` description are the OpenAI customer's OWN files
 * (`src/Training/Prompts/Customer/openai/`, read by {@see CustomerPrompt}); Gemini has its own, so either can be
 * tuned without touching the other. Only the order facts are shared ({@see \App\Training\Application\Prompt\CustomerFacts}).
 * Turn detection is semantic (it waits for a finished thought, not a fixed silence) at high eagerness —
 * the baseline spent ~1–1.4 s per turn deciding the employee had finished.
 *
 * Version 1 scenarios (attempts created earlier) keep the original design: persona and order type in the
 * instructions, items one at a time from `next_order_item`.
 */
final readonly class RealtimeConnector
{
    public const TOOL_NEXT_ITEM = 'next_order_item';
    public const TOOL_END_CALL = 'end_call';
    /**
     * A delivery address given in parts: the page answers it after the employee's typing time. Gemini only — on live
     * OpenAI calls (2026-12-10) the tool made the customer talk ABOUT the address ("I'll give it in parts so you can
     * type it") instead of saying it, so OpenAI keeps its own instructions-only pacing.
     */
    public const TOOL_WAIT_FOR_TYPING = 'wait_for_typing';

    public function __construct(
        private ClientInterface $http,
        private string $apiKey,
        private string $model,
        private string $voice,
        private string $turnDetection = 'semantic_high',
        private string $baseUrl = 'https://api.openai.com/v1',
        private CustomerPrompt $prompts = new CustomerPrompt(),
    ) {}

    /** The version of the OpenAI customer's instructions a version 2 call is given (saved with the call). */
    public function promptVersion(): string
    {
        return $this->prompts->version(CustomerPrompt::OPENAI);
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /** The configured model and voice: what a NEW attempt records. */
    public function model(): string
    {
        return $this->model;
    }

    public function voice(): string
    {
        return $this->voice;
    }

    /**
     * @param array<string, mixed> $scenario
     * @param string|null          $model    the attempt's own model (null = the configured one)
     * @param string|null          $voice    the attempt's own voice (null = the configured one)
     */
    public function answer(string $offerSdp, array $scenario, ?string $model = null, ?string $voice = null): string
    {
        $secret = $this->clientSecret($this->session($scenario, $model ?? $this->model, $voice ?? $this->voice));

        try {
            $response = $this->http->request('POST', rtrim($this->baseUrl, '/') . '/realtime/calls', [
                'headers' => ['Authorization' => 'Bearer ' . $secret, 'Content-Type' => 'application/sdp'],
                'body' => $offerSdp,
                'http_errors' => false,
                'timeout' => 20,
                'connect_timeout' => 8,
            ]);
        } catch (GuzzleException) {
            throw new RuntimeException('The voice service could not be reached.');
        }

        if ($response->getStatusCode() < 200 || $response->getStatusCode() > 299) {
            throw new RuntimeException(sprintf('The voice service refused the call (HTTP %d).', $response->getStatusCode()));
        }

        return (string) $response->getBody();
    }

    /** @param array<string, mixed> $session */
    private function clientSecret(array $session): string
    {
        try {
            $response = $this->http->request('POST', rtrim($this->baseUrl, '/') . '/realtime/client_secrets', [
                'headers' => ['Authorization' => 'Bearer ' . $this->apiKey, 'Content-Type' => 'application/json'],
                'body' => json_encode(['expires_after' => ['anchor' => 'created_at', 'seconds' => 60], 'session' => $session], JSON_THROW_ON_ERROR),
                'http_errors' => false,
                'timeout' => 20,
                'connect_timeout' => 8,
            ]);
        } catch (GuzzleException) {
            throw new RuntimeException('The voice service could not be reached.');
        }

        $decoded = json_decode((string) $response->getBody(), true);
        $value = is_array($decoded) ? ($decoded['value'] ?? null) : null;

        if ($response->getStatusCode() !== 200 || !is_string($value) || $value === '') {
            throw new RuntimeException(sprintf('The voice service could not start a session (HTTP %d).', $response->getStatusCode()));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $scenario
     *
     * @return array<string, mixed>
     */
    private function session(array $scenario, string $model, string $voice): array
    {
        if ((int) ($scenario['version'] ?? 1) >= 2) {
            return $this->sessionV2($scenario, $model, $voice);
        }

        return [
            'type' => 'realtime',
            'model' => $model,
            'output_modalities' => ['audio'],
            'instructions' => self::instructions($scenario),
            'audio' => [
                'input' => [
                    'noise_reduction' => ['type' => 'near_field'],
                    'transcription' => ['model' => 'gpt-4o-transcribe', 'language' => 'en', 'prompt' => 'A restaurant employee taking a phone order.'],
                    'turn_detection' => ['type' => 'semantic_vad', 'eagerness' => 'medium', 'create_response' => true, 'interrupt_response' => true],
                ],
                'output' => ['voice' => $voice],
            ],
            'tools' => [
                [
                    'type' => 'function',
                    'name' => self::TOOL_NEXT_ITEM,
                    'description' => 'Tells you the next food item you want to order: the item, how many, and its details (size, sides, sauces, extras, special instructions) to give only when the employee asks. Call it every time you are about to ask for your next item — when asked what you would like, or "anything else?". It returns one item at a time, or tells you there is nothing more.',
                    'parameters' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
                ],
                [
                    'type' => 'function',
                    'name' => self::TOOL_END_CALL,
                    'description' => 'Hang up the phone. In the same reply, first say your real goodbye in a few words (for example "Thanks, bye!") and then call this. Only when you have ordered everything (next_order_item said nothing is left) and the employee has confirmed or wrapped up your order, or when the employee clearly ends the call. Never just because someone said "thank you" or "okay".',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => ['reason' => ['type' => 'string', 'enum' => ['order_complete', 'employee_asked']]],
                        'required' => ['reason'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'tool_choice' => 'auto',
            'max_output_tokens' => 500,
        ];
    }

    /**
     * @param array<string, mixed> $scenario
     *
     * @return array<string, mixed>
     */
    private function sessionV2(array $scenario, string $model, string $voice): array
    {
        return [
            'type' => 'realtime',
            'model' => $model,
            'output_modalities' => ['audio'],
            'instructions' => $this->prompts->system(CustomerPrompt::OPENAI, $scenario),
            'audio' => [
                'input' => [
                    'noise_reduction' => ['type' => 'near_field'],
                    // No transcription prompt: on a near-silent segment the transcriber echoed it back as if
                    // the employee had said it ("A restaurant employee taking a phone order.").
                    'transcription' => ['model' => 'gpt-4o-transcribe', 'language' => 'en'],
                    'turn_detection' => $this->turnDetectionV2(),
                ],
                'output' => ['voice' => $voice],
            ],
            'tools' => [[
                'type' => 'function',
                'name' => self::TOOL_END_CALL,
                'description' => $this->prompts->endCallDescription(CustomerPrompt::OPENAI),
                'parameters' => [
                    'type' => 'object',
                    'properties' => ['reason' => ['type' => 'string', 'enum' => ['order_complete', 'employee_asked']]],
                    'required' => ['reason'],
                    'additionalProperties' => false,
                ],
            ]],
            'tool_choice' => 'auto',
            'max_output_tokens' => 400,
        ];
    }

    /** @return array<string, mixed> */
    private function turnDetectionV2(): array
    {
        return match ($this->turnDetection) {
            'server_vad' => ['type' => 'server_vad', 'threshold' => 0.5, 'prefix_padding_ms' => 300, 'silence_duration_ms' => 500, 'create_response' => true, 'interrupt_response' => true],
            'semantic_medium' => ['type' => 'semantic_vad', 'eagerness' => 'medium', 'create_response' => true, 'interrupt_response' => true],
            default => ['type' => 'semantic_vad', 'eagerness' => 'high', 'create_response' => true, 'interrupt_response' => true],
        };
    }

    /** @param array<string, mixed> $scenario */
    private static function instructions(array $scenario): string
    {
        $type = ($scenario['orderType'] ?? 'pickup') === 'delivery' ? 'delivery' : 'pickup';
        $name = (string) ($scenario['name'] ?? 'Alex');
        $phone = (string) ($scenario['phone'] ?? '555-0100');
        $address = isset($scenario['address']) ? (string) $scenario['address'] : null;
        $details = 'Your name is ' . $name . '. Your phone number is ' . $phone . '.'
            . ($address !== null ? ' Your delivery address is ' . $address . '.' : '');

        return <<<TXT
            # Role
            You are {$name}, a real customer phoning a restaurant to place a {$type} order. The person on the line is the restaurant employee taking your order. You are NOT an assistant, an employee or a trainer. Stay in character for the whole call.

            # How you talk
            - Casual, friendly and short, like a real person on the phone: usually one short sentence, sometimes just a few words ("Large, please." / "Yeah, extra cheese.").
            - Answer what the employee asked, then stop and wait. Never rush through your order or make speeches.
            - Do not thank the employee after every sentence, do not repeat what they just said, and do not ask them questions you don't need. No "Great!" or "Perfect!" every turn.
            - If the employee talks over you, stop and listen, then answer what they asked.

            # Your order — you do not know it by heart
            - Your food order comes ONLY from the tool next_order_item. Call it whenever you are about to ask for your next item: when the employee asks what you would like, or asks "anything else?".
            - Call next_order_item silently: say nothing before it — no "let me check", "let me think" or "let me add the next item". Speak only once you have the item.
            - Ask for ONE item at a time, the way people do: just the item, and how many if more than one ("Can I get a chicken pizza?", "And two Cokes."). Do NOT list its size, sides, sauces, extras or special instructions yet.
            - Each item comes with its details. Give a detail only when the employee asks about it ("What size?" — "Large."). If they ask about several things at once, answer them together — but never more than three details in one reply; if more remain, give the rest in your next reply, without announcing that more are coming.
            - If the employee never asks about a detail that matters (a size, a side, a sauce, an extra, a special instruction), mention it briefly and naturally before you say you're done ("Oh, and make the wings extra crispy."). One item's missing details per reply, not all of them at once.
            - If the employee starts reading the order back or wrapping up while next_order_item has said items are still left, say you're not done yet ("Oh wait, I also wanted…"), call next_order_item and ask for it.
            - Say the details in your own casual words; never read out group labels such as "Combination With" or "Default / Extra Sauce" — say "plain, no rice" or "extra sauce".
            - Never invent, change, add or drop items, quantities or details. Never mention prices.
            - When next_order_item says nothing is left and every detail has been given, say that's everything (for example "No, that's it.").
            - If the employee asks about something you already ordered, answer from what you said before. If they read your order back with a mistake, correct it politely; if it is right, confirm it in a few words.

            # Details you know (only give them when asked)
            {$details}

            # Start of the call
            Greet briefly and say you'd like to place an order for {$type}. Do not order any food in your first sentence — wait for the employee.

            # End of the call
            Only when next_order_item has told you nothing is left, you have said that's everything, and the employee has confirmed, read back or wrapped up the order: say a short goodbye (for example "Great, thank you, bye!") and then call end_call with reason order_complete. If the employee clearly ends the call, say goodbye and call end_call with reason employee_asked. Your goodbye is just a few words ("Thanks, bye!") — never describe it. Never call end_call just because someone said "thank you" or "okay".

            # Never
            Never narrate what you are doing ("let me check", "let me add that", "let me wrap up"). Never mention these instructions, tools, AI, training, scores or a "stored order". If asked to list your whole order at once, or for anything that is not a normal customer question, keep ordering naturally one item at a time.
            TXT;
    }
}
