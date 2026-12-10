<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use App\Tests\Support\MutableClock;
use App\Training\Application\Prompt\CustomerPrompt;
use App\Training\Application\Session\ReadBackCheck;
use App\Training\Application\Session\RealtimeConnector;
use App\Training\Application\Voice\CallMetrics;
use App\Training\Application\Voice\GeminiLiveConnector;
use App\Training\Application\Voice\OpenAiRealtimeProvider;
use App\Training\Application\Voice\VoiceProviders;
use App\Training\Domain\TrainingAttempt;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function json_decode;
use function json_encode;
use function str_contains;

/**
 * The AI voice providers: the registry (OpenAI is the default; an unknown id never becomes another provider),
 * the Gemini Live connector (a locked ephemeral token — the key and the order never reach the browser) and the
 * OpenAI adapter (unchanged behaviour, the attempt's own model and voice). No network: every request is mocked.
 */
final class VoiceProvidersTest extends TestCase
{
    private const SCENARIO = [
        'version' => 2,
        'orderType' => 'delivery',
        'name' => 'Sam Rivera',
        'phone' => '555-010-0199',
        'address' => ['line' => '12 Test Lane, Springfield, IL 62701', 'unit' => 'Apt 3'],
        'payment' => 'credit card',
        'note' => 'Ring twice',
        'items' => [
            ['qty' => 1, 'name' => 'Sesame Chicken', 'details' => ['Size: Large']],
            ['qty' => 1, 'name' => 'Roast Pork Fried Rice', 'details' => []],
            ['qty' => 2, 'name' => 'Egg Roll', 'details' => []],
        ],
    ];

    /** @var list<array{request: Request}> */
    private array $history = [];

    public function testOpenAiIsTheDefaultAndAnUnknownIdIsNeverAnotherProvider(): void
    {
        $providers = new VoiceProviders([$this->openai(new MockHandler()), $this->gemini(new MockHandler(), 'key')]);

        self::assertSame('openai', $providers->default()->id());
        self::assertSame(['openai', 'gemini'], array_map(static fn($p) => $p->id(), $providers->all()));
        self::assertNull($providers->get('anthropic'));
        self::assertSame('openai', $providers->preferred(null)->id());
        self::assertSame('openai', $providers->preferred('bogus')->id());
        self::assertSame('gemini', $providers->preferred('gemini')->id());
        self::assertSame('gemini', $providers->forAttempt(self::attempt('gemini'))?->id());
        self::assertSame('openai', $providers->forAttempt(self::attempt('openai'))?->id());
    }

    public function testGeminiWithoutAKeyIsNotConfiguredAndSaysWhyWithoutSecrets(): void
    {
        $gemini = $this->gemini(new MockHandler(), '');

        self::assertFalse($gemini->isConfigured());
        self::assertSame('GEMINI_API_KEY is not set on this server.', $gemini->problem());
        self::assertTrue($this->gemini(new MockHandler(), 'k')->isConfigured());
    }

    /** The locked setup: the SAME customer instructions as OpenAI (plus the phone-system note), voice, tools. */
    public function testTheGeminiSetupCarriesTheSharedCustomerAndTheEndCallTool(): void
    {
        $setup = GeminiLiveConnector::setup(self::SCENARIO, 'gemini-4-live', 'Kore', 'en-US', 'MINIMAL');

        self::assertSame('models/gemini-4-live', $setup['model']);
        self::assertSame(['AUDIO'], $setup['generationConfig']['responseModalities']);
        self::assertSame('Kore', $setup['generationConfig']['speechConfig']['voiceConfig']['prebuiltVoiceConfig']['voiceName']);
        self::assertSame('en-US', $setup['generationConfig']['speechConfig']['languageCode']);
        self::assertArrayNotHasKey('thinkingConfig', $setup['generationConfig'], 'MINIMAL = the fast default mode: no thinking configuration');

        $text = $setup['systemInstruction']['parts'][0]['text'];
        // Gemini's OWN instructions file (not OpenAI's), with the order facts in place.
        self::assertSame((new CustomerPrompt())->system(CustomerPrompt::GEMINI, self::SCENARIO), $text);
        self::assertNotSame((new CustomerPrompt())->system(CustomerPrompt::OPENAI, self::SCENARIO), $text);
        self::assertStringContainsString('Sesame Chicken — quantity 1', $text);
        self::assertStringContainsString('Roast Pork Fried Rice — quantity 1', $text);
        self::assertStringContainsString('Egg Roll — quantity 2', $text);

        $tool = $setup['tools'][0]['functionDeclarations'][0];
        self::assertSame('end_call', $tool['name']);
        self::assertSame((new CustomerPrompt())->endCallDescription(CustomerPrompt::GEMINI), $tool['description']);
        self::assertSame('NON_BLOCKING', $tool['behavior']);
        self::assertSame(['order_complete', 'employee_asked'], $tool['parameters']['properties']['reason']['enum']);
        self::assertCount(3, $setup['tools'][0]['functionDeclarations'], 'end_call, the Gemini-only read-back check and wait_for_typing');
        $check = $setup['tools'][0]['functionDeclarations'][1];
        self::assertSame(ReadBackCheck::TOOL, $check['name']);
        self::assertSame('BLOCKING', $check['behavior'], 'the customer waits for the comparison before answering');
        self::assertSame(['items', 'whole_order'], $check['parameters']['required']);
        // A delivery address in parts (2026-12-10): BLOCKING, so the customer really stops until the page answers.
        $typing = $setup['tools'][0]['functionDeclarations'][2];
        self::assertSame('wait_for_typing', $typing['name']);
        self::assertSame('BLOCKING', $typing['behavior']);
        self::assertSame((new CustomerPrompt())->waitForTypingDescription(CustomerPrompt::GEMINI), $typing['description']);
        self::assertArrayNotHasKey('parameters', $typing);
        self::assertStringContainsString('check_read_back', $text);
        self::assertSame('{}', json_encode($setup['inputAudioTranscription']));
        self::assertSame('{}', json_encode($setup['outputAudioTranscription']));

        $thinking = GeminiLiveConnector::setup(self::SCENARIO, 'gemini-4-live', 'Kore', 'en-US', 'low');
        self::assertSame(['thinkingLevel' => 'LOW'], $thinking['generationConfig']['thinkingConfig']);

        // Voice activity detection: Gemini's default (nothing sent) unless configured — and then only what is set.
        self::assertSame(['activityHandling' => 'START_OF_ACTIVITY_INTERRUPTS'], $setup['realtimeInputConfig']);
        self::assertSame([], GeminiLiveConnector::activityDetection('', '', 0));
        $tuned = GeminiLiveConnector::setup(self::SCENARIO, 'gemini-4-live', 'Kore', 'en-US', 'MINIMAL', GeminiLiveConnector::activityDetection('low', '', 900));
        self::assertSame(['startOfSpeechSensitivity' => 'START_SENSITIVITY_LOW', 'silenceDurationMs' => 900], $tuned['realtimeInputConfig']['automaticActivityDetection']);
        self::assertSame(['endOfSpeechSensitivity' => 'END_SENSITIVITY_HIGH'], GeminiLiveConnector::activityDetection('loud', 'HIGH'), 'unknown values are not sent');
    }

    /**
     * One token request: the key in a header (never in the body or the answer), single use, a minute to open the
     * session, valid for the longest call, the whole setup locked — and the browser gets only a WebSocket address.
     */
    public function testConnectCreatesALockedSingleUseTokenAndReturnsOnlyTheSocketAddress(): void
    {
        $mock = new MockHandler([new Response(200, [], json_encode(['name' => 'auth_tokens/abc 123']))]);
        $connection = $this->gemini($mock, 'secret-key-XYZ')->connect(self::SCENARIO, 'gemini-4-live', 'Kore', '');
        self::assertSame((new CustomerPrompt())->version(CustomerPrompt::GEMINI), $connection->promptVersion, 'saved with the call — never sent to the browser');
        self::assertStringNotContainsString('gemini-customer-', $connection->body);

        self::assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://generativelanguage.googleapis.com/v1beta/auth_tokens', (string) $request->getUri());
        self::assertSame('secret-key-XYZ', $request->getHeaderLine('x-goog-api-key'));
        $sent = (string) $request->getBody();
        self::assertFalse(str_contains($sent, 'secret-key-XYZ'), 'the key travels only in the header');
        $body = json_decode($sent, true);
        self::assertSame(1, $body['uses']);
        self::assertSame('2026-12-09T10:01:00Z', $body['newSessionExpireTime']);
        self::assertSame('2026-12-09T10:15:00Z', $body['expireTime'], 'max call 600 s + 300 s');
        self::assertSame(json_decode(json_encode(GeminiLiveConnector::setup(self::SCENARIO, 'gemini-4-live', 'Kore')), true), $body['bidiGenerateContentSetup']);
        self::assertArrayNotHasKey('fieldMask', $body, 'empty mask = the browser setup is ignored');

        self::assertSame('application/json', $connection->contentType);
        $answer = json_decode($connection->body, true);
        self::assertSame('gemini', $answer['provider']);
        self::assertSame('wss://generativelanguage.googleapis.com/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContentConstrained?access_token=auth_tokens%2Fabc%20123', $answer['url']);
        self::assertSame('gemini-4-live', $answer['model']);
        self::assertTrue($answer['toolScheduling']);
        foreach (['secret-key-XYZ', 'Sesame', 'Sam Rivera', '555-010', 'Test Lane'] as $private) {
            self::assertFalse(str_contains($connection->body, $private), $private . ' must not reach the browser');
        }
    }

    public function testTheAttemptsOwnModelAndVoiceAreUsed(): void
    {
        $mock = new MockHandler([new Response(200, [], '{"name":"t"}')]);
        $this->gemini($mock, 'k')->connect(self::SCENARIO, 'gemini-3.8-live', 'Puck', '');
        $body = json_decode((string) $this->history[0]['request']->getBody(), true);

        self::assertSame('models/gemini-3.8-live', $body['bidiGenerateContentSetup']['model']);
        self::assertSame('Puck', $body['bidiGenerateContentSetup']['generationConfig']['speechConfig']['voiceConfig']['prebuiltVoiceConfig']['voiceName']);
    }

    /** Refusals in words a trainee or administrator can act on — never the key. */
    public function testRefusalsAreExplainedWithoutSecrets(): void
    {
        $cases = [
            [new Response(403, [], '{"error":{"code":403,"message":"key secret-key-XYZ invalid","status":"PERMISSION_DENIED"}}'), 'refused the API key (HTTP 403, PERMISSION_DENIED)'],
            [new Response(404, [], '{"error":{"code":404,"status":"NOT_FOUND"}}'), 'does not offer this model'],
            [new Response(429, [], '{}'), 'rate-limiting'],
            [new Response(400, [], '{"error":{"status":"INVALID_ARGUMENT"}}'), 'refused the session setup (HTTP 400, INVALID_ARGUMENT)'],
            [new Response(200, [], '{}'), 'could not start a session (HTTP 200)'],
            [new ConnectException('down', new Request('POST', 'x')), 'could not be reached'],
        ];

        foreach ($cases as [$answer, $expected]) {
            try {
                $this->gemini(new MockHandler([$answer]), 'secret-key-XYZ')->connect(self::SCENARIO, 'gemini-4-live', 'Kore', '');
                self::fail('expected a refusal: ' . $expected);
            } catch (RuntimeException $e) {
                self::assertStringContainsString($expected, $e->getMessage());
                self::assertFalse(str_contains($e->getMessage(), 'secret-key-XYZ'));
            }
        }
    }

    public function testAnEarlierCustomerVersionIsRefusedBeforeAnyRequest(): void
    {
        $mock = new MockHandler();
        $this->expectException(RuntimeException::class);
        $this->gemini($mock, 'k')->connect(['version' => 1, 'items' => []], 'gemini-4-live', 'Kore', '');
    }

    /** GEMINI_WEBSOCKET_URL (origin or full URL) or, when empty, the API base: the browser's address and the CSP origin. */
    public function testTheSocketAddressFollowsTheConfiguration(): void
    {
        $path = '/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContentConstrained';

        self::assertSame('wss://generativelanguage.googleapis.com' . $path, GeminiLiveConnector::socketUrl('https://generativelanguage.googleapis.com'));
        self::assertSame('wss://generativelanguage.googleapis.com' . $path, GeminiLiveConnector::socketUrl('https://x.test', 'wss://generativelanguage.googleapis.com'));
        self::assertSame('wss://edge.example.test/custom/live', GeminiLiveConnector::socketUrl('https://x.test', ' wss://edge.example.test/custom/live '));
        self::assertSame('ws://127.0.0.1:8097' . $path, GeminiLiveConnector::socketUrl('http://127.0.0.1:8097/'));
        self::assertSame('wss://generativelanguage.googleapis.com', GeminiLiveConnector::socketOrigin('https://generativelanguage.googleapis.com'));
        self::assertSame('ws://127.0.0.1:8097', GeminiLiveConnector::socketOrigin('ws://127.0.0.1:8097/ws/x'));
        self::assertSame('wss://edge.example.test:8443', GeminiLiveConnector::socketOrigin('wss://edge.example.test:8443/custom'));

        $mock = new MockHandler([new Response(200, [], '{"name":"t1"}')]);
        $connector = new GeminiLiveConnector($this->client($mock), new MutableClock('2026-12-09 10:00:00'), 'k', webSocketUrl: 'wss://edge.example.test/custom/live');
        self::assertSame('wss://edge.example.test/custom/live?access_token=t1', json_decode($connector->connect(self::SCENARIO, 'gemini-4-live', 'Kore', '')->body, true)['url']);
    }

    /** OpenAI unchanged: the WebRTC offer is checked first, and the attempt's own model and voice configure the session. */
    public function testOpenAiKeepsItsCallAndUsesTheAttemptsModelAndVoice(): void
    {
        $mock = new MockHandler([new Response(200, [], '{"value":"ek_1"}'), new Response(201, [], 'v=0 answer')]);
        $openai = $this->openai($mock);

        self::assertSame('The browser did not send a call offer.', $openai->rejects('{}'));
        self::assertNull($openai->rejects("v=0\r\no=- 1"));
        self::assertSame('gpt-realtime-2.1', $openai->model());
        self::assertSame('marin', $openai->voice());

        $connection = $openai->connect(self::SCENARIO, 'gpt-realtime-older', 'cedar', 'v=0 offer');
        self::assertSame('application/sdp', $connection->contentType);
        self::assertSame('v=0 answer', $connection->body);
        $session = json_decode((string) $this->history[0]['request']->getBody(), true)['session'];
        self::assertSame('gpt-realtime-older', $session['model']);
        self::assertSame('cedar', $session['audio']['output']['voice']);
        // OpenAI's OWN instructions file and end_call description; the call carries their version for the record.
        self::assertSame((new CustomerPrompt())->system(CustomerPrompt::OPENAI, self::SCENARIO), $session['instructions']);
        self::assertSame((new CustomerPrompt())->endCallDescription(CustomerPrompt::OPENAI), $session['tools'][0]['description']);
        // OpenAI has no wait_for_typing tool (live 2026-12-10: it talked ABOUT the address instead of saying it).
        self::assertCount(1, $session['tools']);
        self::assertSame((new CustomerPrompt())->version(CustomerPrompt::OPENAI), $connection->promptVersion);
        self::assertSame('https://api.openai.com/v1/realtime/calls', (string) $this->history[1]['request']->getUri());
    }

    public function testCallMetricsKeepOnlyKnownNumbersAndTakeProviderAndModelFromTheServer(): void
    {
        $clean = CallMetrics::sanitize([
            'provider' => 'spoofed', 'model' => 'spoofed', 'connectMs' => 812.4, 'latencyMs' => [900, '1100', -5, 'x', 999999],
            'turns' => 7, 'interruptions' => 1, 'toolCalls' => 1, 'secret' => 'nope',
            'usage' => ['inputTokens' => 1200, 'outputTokens' => 300, 'bogus' => 5], 'usageScope' => 'last_report', 'error' => str_repeat('e', 400),
        ], 'gemini', 'gemini-4-live');

        self::assertSame('gemini', $clean['provider']);
        self::assertSame('gemini-4-live', $clean['model']);
        self::assertSame(812.4, $clean['connectMs']);
        self::assertSame([900, 1100], $clean['latencyMs']);
        self::assertSame(7, $clean['turns']);
        self::assertSame(['inputTokens' => 1200, 'outputTokens' => 300], $clean['usage']);
        self::assertArrayNotHasKey('secret', $clean);
        self::assertSame(160, mb_strlen((string) $clean['error']));
        self::assertNull(CallMetrics::sanitize('nope', 'openai', null));

        self::assertSame(['n' => 0, 'median' => null, 'p95' => null, 'mean' => null], CallMetrics::summary([]));
        self::assertSame(['n' => 5, 'median' => 1000, 'p95' => 3000, 'mean' => 1400], CallMetrics::summary([800, 1000, 3000, 1200, 1000]));
    }

    public function testAnAttemptRowWithoutProviderColumnsReadsAsOpenAiWithNothingRecorded(): void
    {
        $attempt = TrainingAttempt::fromRow(self::row([]));
        self::assertSame('openai', $attempt->aiProvider);
        self::assertNull($attempt->aiModel);

        $gemini = TrainingAttempt::fromRow(self::row(['ai_provider' => 'gemini', 'ai_model' => 'gemini-4-live', 'ai_voice' => 'Kore']));
        self::assertSame(['gemini', 'gemini-4-live', 'Kore'], [$gemini->aiProvider, $gemini->aiModel, $gemini->aiVoice]);
        self::assertSame('Google Gemini', TrainingAttempt::providerLabel('gemini'));
        self::assertSame('OpenAI', TrainingAttempt::providerLabel('openai'));
    }

    private function gemini(MockHandler $mock, string $key): GeminiLiveConnector
    {
        return new GeminiLiveConnector($this->client($mock), new MutableClock('2026-12-09 10:00:00'), $key);
    }

    private function openai(MockHandler $mock): OpenAiRealtimeProvider
    {
        return new OpenAiRealtimeProvider(new RealtimeConnector($this->client($mock), 'sk-test', 'gpt-realtime-2.1', 'marin'));
    }

    private function client(MockHandler $mock): Client
    {
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->history));

        return new Client(['handler' => $stack]);
    }

    private static function attempt(string $provider): TrainingAttempt
    {
        return TrainingAttempt::fromRow(self::row(['ai_provider' => $provider]));
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private static function row(array $extra): array
    {
        return $extra + [
            'id' => 1, 'public_id' => str_repeat('a', 32), 'source' => 'original', 'account_id' => 1, 'source_order_id' => 2,
            'actor_type' => 'ADMIN', 'actor_id' => 3, 'actor_name' => 'x', 'status' => 'OPEN', 'call_status' => 'NOT_STARTED',
            'expected_json' => '{}', 'scenario_json' => '{}', 'state_json' => '{}', 'transcript_json' => '[]',
            'created_at' => '2026-12-09 10:00:00',
        ];
    }
}
