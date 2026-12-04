<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use App\Training\Client\HttpOriginalOrderClient;
use App\Training\Client\OriginalOrderApiFailed;
use App\Training\Client\OriginalOrderApiSettings;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

use function array_keys;
use function array_map;
use function json_decode;
use function json_encode;
use function range;
use function sort;
use function str_repeat;
use function strlen;

use const JSON_THROW_ON_ERROR;

/**
 * The Original Order client, against a mocked transport — no request leaves the machine.
 *
 * What matters most: the payment secrets never survive the client, the token travels only in the
 * Authorization header and never in an error, and an answer the importer cannot trust is refused rather
 * than read as "no orders".
 */
final class HttpOriginalOrderClientTest extends TestCase
{
    private const TOKEN = 'test-token-not-real-0000';
    private const LIST_URL = 'https://api.order58.test/api/order-data/list';

    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    public function testListPostsJsonWithTheBearerTokenAndRedactsPaymentSecrets(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], json_encode(['Orders' => [$this->order()]], JSON_THROW_ON_ERROR))]);

        $orders = $client->listOrders(987655901, '2026-12-01', '2026-12-03');

        self::assertCount(1, $orders);
        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame(self::LIST_URL, (string) $request->getUri());
        self::assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(
            ['account_id' => '987655901', 'date_from' => '2026-12-01', 'date_to' => '2026-12-03'],
            json_decode((string) $request->getBody(), true, 8, JSON_THROW_ON_ERROR),
        );

        $serialised = json_encode($orders, JSON_THROW_ON_ERROR);
        foreach (['cvv', 'card_num', 'exp_date', 'street1', '"999"', 'tokFAKEFAKEFAKE'] as $secret) {
            self::assertStringNotContainsString($secret, $serialised, $secret . ' must not survive the client');
        }
        // The provable last four digits are the one card fact kept.
        self::assertSame('4242', $orders[0]['card_last4'] ?? null);
        // Everything else the importer needs is still there.
        self::assertStringContainsString('5551234567', $serialised);
    }

    public function testItemsAreRedactedAndHashedStably(): void
    {
        $item = [
            'id' => '501',
            'order_id' => '16800411',
            'account_id' => '42',
            'data' => json_encode(['product' => ['id' => 7, 'name' => 'Pizza'], 'cvv' => '123'], JSON_THROW_ON_ERROR),
        ];
        $body = json_encode(['OrderItems' => [$item]], JSON_THROW_ON_ERROR);
        $client = $this->client([new GuzzleResponse(200, [], $body), new GuzzleResponse(200, [], $body)]);

        $first = $client->listItemsFor(987655901, [16800411], 4)[16800411];
        $second = $client->listItemsFor(987655901, [16800411], 4)[16800411];

        self::assertIsArray($first);
        self::assertIsArray($second);
        self::assertCount(1, $first['items']);
        self::assertStringNotContainsString('cvv', json_encode($first['items'], JSON_THROW_ON_ERROR));
        self::assertSame($first['hash'], $second['hash']);
        self::assertSame(64, strlen($first['hash']));
        $request = $this->history[0]['request'];
        self::assertSame(
            ['account_id' => '987655901', 'order_id' => '16800411'],
            json_decode((string) $request->getBody(), true, 8, JSON_THROW_ON_ERROR),
        );
        self::assertSame('https://api.order58.test/api/order-item-data/list', (string) $request->getUri());
        self::assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
    }

    /** One request per order (Order58 takes no list of orders), each answer kept under its own order. */
    public function testSeveralOrdersAreAskedOneRequestEachAndKeyedByOrder(): void
    {
        $answer = static fn(int $order, int $lines): GuzzleResponse => new GuzzleResponse(200, [], json_encode([
            'OrderItems' => array_map(static fn(int $i): array => ['id' => (string) ($order * 10 + $i), 'order_id' => (string) $order], range(1, $lines)),
        ], JSON_THROW_ON_ERROR));
        $client = $this->client([$answer(11, 1), $answer(12, 2), $answer(13, 3)]);
        $seen = [];

        $answers = $client->listItemsFor(5, [11, 12, 13], 2, static function (int $order) use (&$seen): void {
            $seen[] = $order;
        });

        self::assertSame([11, 12, 13], self::sorted(array_keys($answers)));
        self::assertCount(1, self::answer($answers[11])['items']);
        self::assertCount(2, self::answer($answers[12])['items']);
        self::assertCount(3, self::answer($answers[13])['items']);
        self::assertSame([11, 12, 13], self::sorted($seen), 'progress is reported once per order');
        self::assertCount(3, $this->history);

        foreach ($this->history as $i => $entry) {
            self::assertSame(
                ['account_id' => '5', 'order_id' => (string) (11 + $i)],
                json_decode((string) $entry['request']->getBody(), true, 8, JSON_THROW_ON_ERROR),
            );
        }
    }

    /** One order's failure is that order's answer; the others still arrive. */
    public function testOneOrdersFailureDoesNotFailTheOthers(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, [], '{"OrderItems":[]}'),
            new GuzzleResponse(503),
            new GuzzleResponse(429, ['Retry-After' => '17']),
            new ConnectException('cURL error 28 to ' . self::LIST_URL, new GuzzleRequest('POST', self::LIST_URL)),
        ]);

        $answers = $client->listItemsFor(5, [1, 2, 3, 4], 4);

        self::assertSame([], self::answer($answers[1])['items']);
        self::assertSame(OriginalOrderApiFailed::SERVER_ERROR, self::failure($answers[2])->kind);
        self::assertSame(OriginalOrderApiFailed::RATE_LIMITED, self::failure($answers[3])->kind);
        self::assertSame(17, self::failure($answers[3])->retryAfterSeconds);
        self::assertSame(OriginalOrderApiFailed::UNREACHABLE, self::failure($answers[4])->kind);
        self::assertStringNotContainsString('order58.test', self::failure($answers[4])->getMessage());
        self::assertStringNotContainsString(self::TOKEN, self::failure($answers[4])->getMessage());
    }

    public function testAnItemAnswerDeclaredTooLargeIsRefusedBeforeItIsRead(): void
    {
        $client = $this->client([new GuzzleResponse(200, ['Content-Length' => '999999'], '{"OrderItems":[]}')], maxBytes: 1024);

        self::assertSame(OriginalOrderApiFailed::TOO_LARGE, self::failure($client->listItemsFor(5, [1], 1)[1])->kind);
    }

    public function testAnItemAnswerLargerThanTheCeilingIsRefused(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], '{"OrderItems":[{"id":"1","pad":"' . str_repeat('x', 5000) . '"}]}')], maxBytes: 1024);

        self::assertSame(OriginalOrderApiFailed::TOO_LARGE, self::failure($client->listItemsFor(5, [1], 1)[1])->kind);
    }

    public function testNoOrdersMeansNoRequest(): void
    {
        $client = $this->client([]);

        self::assertSame([], $client->listItemsFor(5, [], 8));
        self::assertSame([], $this->history);
    }

    public function testAnEmptyItemListIsAnAnswer(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], '{"OrderItems":[]}')]);

        self::assertSame([], self::answer($client->listItemsFor(1, [2], 1)[2])['items']);
    }

    /** @dataProvider statusFailures */
    public function testStatusesBecomeTypedFailures(int $status, string $kind, bool $transient): void
    {
        $client = $this->client([new GuzzleResponse($status, [], '{"error":"no"}')]);

        $failure = $this->failureOf(static fn() => $client->listOrders(1, '2026-12-01', '2026-12-01'));

        self::assertSame($kind, $failure->kind);
        self::assertSame($transient, $failure->isTransient());
        self::assertStringNotContainsString(self::TOKEN, $failure->getMessage());
    }

    /** @return iterable<string, array{int, string, bool}> */
    public static function statusFailures(): iterable
    {
        yield '401' => [401, OriginalOrderApiFailed::AUTH, false];
        yield '403' => [403, OriginalOrderApiFailed::AUTH, false];
        yield '400' => [400, OriginalOrderApiFailed::REFUSED, false];
        yield '500' => [500, OriginalOrderApiFailed::SERVER_ERROR, true];
        yield '503' => [503, OriginalOrderApiFailed::SERVER_ERROR, true];
        yield '429' => [429, OriginalOrderApiFailed::RATE_LIMITED, true];
    }

    public function testRetryAfterIsReadAndCapped(): void
    {
        $client = $this->client([
            new GuzzleResponse(429, ['Retry-After' => '17']),
            new GuzzleResponse(429, ['Retry-After' => '999999']),
            new GuzzleResponse(429, ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT']),
        ]);

        $answers = $client->listItemsFor(1, [1, 2, 3], 1);

        self::assertSame(17, self::failure($answers[1])->retryAfterSeconds);
        self::assertSame(3600, self::failure($answers[2])->retryAfterSeconds);
        self::assertNull(self::failure($answers[3])->retryAfterSeconds);
    }

    public function testATransportFailureNamesNeitherTheAddressNorTheToken(): void
    {
        $client = $this->client([new ConnectException('cURL error 28 to ' . self::LIST_URL, new GuzzleRequest('POST', self::LIST_URL))]);

        $failure = $this->failureOf(static fn() => $client->listOrders(1, '2026-12-01', '2026-12-01'));

        self::assertSame(OriginalOrderApiFailed::UNREACHABLE, $failure->kind);
        self::assertTrue($failure->isTransient());
        self::assertStringNotContainsString('order58.test', $failure->getMessage());
        self::assertStringNotContainsString(self::TOKEN, $failure->getMessage());
    }

    /** @dataProvider unreadableAnswers */
    public function testAnAnswerThatCannotBeTrustedIsRefused(string $body, bool $items): void
    {
        $client = $this->client([new GuzzleResponse(200, [], $body)]);

        $failure = $items
            ? self::failure($client->listItemsFor(1, [2], 1)[2])
            : $this->failureOf(static fn() => $client->listOrders(1, '2026-12-01', '2026-12-01'));

        self::assertSame(OriginalOrderApiFailed::MALFORMED, $failure->kind);
        self::assertFalse($failure->isTransient());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function unreadableAnswers(): iterable
    {
        yield 'not json' => ['<html>busy</html>', false];
        yield 'empty' => ['', false];
        yield 'a scalar' => ['"ok"', false];
        yield 'no Orders key' => ['{"orders":[]}', false];
        yield 'Orders is null' => ['{"Orders":null}', false];
        yield 'a continuation marker' => ['{"Orders":[],"next_page":2}', false];
        yield 'no OrderItems key' => ['{"Items":[]}', true];
        yield 'OrderItems is null' => ['{"OrderItems":null}', true];
        yield 'an item that is not an object' => ['{"OrderItems":[{"id":"1"},"x"]}', true];
        yield 'items with a cursor' => ['{"OrderItems":[],"cursor":"abc"}', true];
    }

    public function testAnOversizedAnswerIsRefusedWhileReading(): void
    {
        $client = $this->client(
            [new GuzzleResponse(200, [], '{"Orders":[{"id":"1","pad":"' . str_repeat('x', 5000) . '"}]}')],
            maxBytes: 1024,
        );

        $failure = $this->failureOf(static fn() => $client->listOrders(1, '2026-12-01', '2026-12-01'));

        self::assertSame(OriginalOrderApiFailed::TOO_LARGE, $failure->kind);
    }

    public function testAMissingTokenMakesNoRequest(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], '{"Orders":[]}')], token: '');

        $failure = $this->failureOf(static fn() => $client->listOrders(1, '2026-12-01', '2026-12-01'));

        self::assertSame(OriginalOrderApiFailed::NOT_CONFIGURED, $failure->kind);
        self::assertSame([], $this->history);
    }

    public function testTheItemsAddressIsDerivedFromTheListHostWhenNotConfigured(): void
    {
        $settings = new OriginalOrderApiSettings('https://api.order58.com/api/order-data/list', 'x', '', 5, 25, 1024);

        self::assertSame('https://api.order58.com/api/order-item-data/list', $settings->itemsUrl);
    }

    public function testNoProblemMessageQuotesTheToken(): void
    {
        $settings = new OriginalOrderApiSettings('', self::TOKEN, '', 5, 25, 1024);

        self::assertFalse($settings->isUsable());
        foreach ($settings->problems() as $problem) {
            self::assertStringNotContainsString(self::TOKEN, $problem);
        }
    }

    private static function failure(mixed $answer): OriginalOrderApiFailed
    {
        self::assertInstanceOf(OriginalOrderApiFailed::class, $answer);

        return $answer;
    }

    /** @return array{items: list<array<array-key, mixed>>, hash: string} */
    private static function answer(mixed $answer): array
    {
        self::assertIsArray($answer);

        /** @var array{items: list<array<array-key, mixed>>, hash: string} $answer */
        return $answer;
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /** @param list<mixed> $responses */
    private function client(array $responses, string $token = self::TOKEN, int $maxBytes = 1048576): HttpOriginalOrderClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $psr7 = new HttpFactory();

        return new HttpOriginalOrderClient(
            new GuzzleClient(['handler' => $stack, 'http_errors' => false]),
            $psr7,
            $psr7,
            new OriginalOrderApiSettings(self::LIST_URL, $token, '', 5, 25, $maxBytes),
        );
    }

    private function failureOf(callable $call): OriginalOrderApiFailed
    {
        try {
            $call();
        } catch (OriginalOrderApiFailed $e) {
            return $e;
        }

        self::fail('Expected the client to refuse the answer.');
    }

    /** @return array<string, mixed> an order shaped like Order58's, with made-up payment values */
    private function order(): array
    {
        return [
            'id' => '16800411',
            'account_id' => '987655901',
            'type' => 'take-out',
            'status' => 'completed',
            'created_at' => '1796120000',
            'updated_at' => '1796120100',
            'timezone' => 'America/New_York',
            'total' => '21.50',
            'data' => json_encode([
                'reservation' => ['phone' => '5551234567'],
                'cvv' => '999',
                'card_num' => 'tokFAKEFAKEFAKE|4242',
                'exp_date' => '01/2030',
                'billing_zip' => '10001',
                'street1' => '1 Test Street',
            ], JSON_THROW_ON_ERROR),
        ];
    }
}
