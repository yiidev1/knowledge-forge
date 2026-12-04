<?php

declare(strict_types=1);

namespace App\Training\Client;

use App\Shared\Order58\PaymentSecretRedactor;
use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Pool;
use JsonException;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

use function array_key_exists;
use function hash;
use function implode;
use function is_array;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function preg_match;
use function str_contains;
use function strlen;
use function trim;

use const CURLOPT_MAXFILESIZE;
use const JSON_THROW_ON_ERROR;

/**
 * Order58's Original Order endpoints: `POST order-data/list` and `POST order-item-data/list`.
 *
 * Verified against the live API on 2026-12-04, with the existing `ORDER58_ORDERS_API_TOKEN`:
 *  - list: body `{"account_id","date_from","date_to"}`, answer `{"Orders":[...]}`; both dates inclusive,
 *    at most 7 dates (8 answers HTTP 400). No paging is offered: one answer is the whole range.
 *  - items: body `{"account_id","order_id"}`, answer `{"OrderItems":[...]}`. ONE order per request: a
 *    comma list, an array, `order_ids`, no order id and a date range are all refused (400/500).
 *  - Every order's `data` is a JSON string that carries `cvv`, `card_num`, `exp_date`, `billing_zip` and
 *    `street1`. They are removed here, before any caller sees the record.
 *
 * ## Why item requests go through curl's multi handler, in parallel
 *
 * Measured on the same endpoint: a request sent through PHP's stream handler (`stream => true`) opens a
 * new TCP + TLS connection every time and takes ~1,000 ms; on a reused curl connection the same request
 * takes ~300 ms, of which almost all is Order58's own processing; eight at once take ~1.3 s in total.
 * So the list — one potentially large answer — is read as a bounded stream, and the many small item
 * answers are fetched concurrently on kept-alive connections.
 *
 * No retry inside the client (the runner decides), a size ceiling on every answer, and the token only
 * ever in the Authorization header — never in a log line or an exception message.
 */
final readonly class HttpOriginalOrderClient implements OriginalOrderClientInterface
{
    private const READ_CHUNK_BYTES = 262144;

    /** Keys whose presence means the provider is offering more than it returned. */
    private const CONTINUATION_KEYS = ['next', 'next_page', 'cursor', 'has_more', 'more', 'page_token'];

    public function __construct(
        private ClientInterface $httpClient,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private OriginalOrderApiSettings $settings,
    ) {}

    public function listOrders(int $accountId, string $dateFrom, string $dateTo): array
    {
        $this->assertUsable();

        try {
            // Streamed, so a large week is read in bounded chunks rather than buffered whole first.
            $response = $this->httpClient->send($this->request($this->settings->listUrl, [
                'account_id' => (string) $accountId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ]), ['stream' => true]);
        } catch (GuzzleException) {
            // The detail is dropped on purpose: a transport message quotes the request URI.
            throw OriginalOrderApiFailed::unreachable();
        }

        $this->assertSuccess($response);
        $decoded = $this->decode($this->readBounded($response));

        if (!array_key_exists('Orders', $decoded) || !is_array($decoded['Orders'])) {
            throw OriginalOrderApiFailed::malformed('the answer carried no "Orders" list');
        }

        $this->refuseIfIncomplete($decoded);
        $orders = [];

        /** @var mixed $order */
        foreach ($decoded['Orders'] as $order) {
            // A non-object entry is skipped: one malformed row must not cost the other orders. The
            // importer counts what it could not use.
            if (is_array($order)) {
                $orders[] = PaymentSecretRedactor::redactKeepingCardLastFour($order);
            }
        }

        return $orders;
    }

    public function listItemsFor(int $accountId, array $sourceOrderIds, int $concurrency, ?Closure $onAnswer = null): array
    {
        if ($sourceOrderIds === []) {
            return [];
        }

        $this->assertUsable();
        $limit = $this->settings->maxResponseBytes;
        $answers = [];

        $requests = function () use ($accountId, $sourceOrderIds, $limit): iterable {
            foreach ($sourceOrderIds as $orderId) {
                $request = $this->request($this->settings->itemsUrl, [
                    'account_id' => (string) $accountId,
                    'order_id' => (string) $orderId,
                ]);

                yield $orderId => fn() => $this->httpClient->sendAsync($request, [
                    // Buffered on curl's multi handler: that is what runs them in parallel and keeps
                    // the connections alive. The ceiling is enforced from the declared size, by curl
                    // during the transfer, and again on what actually arrived.
                    'stream' => false,
                    'on_headers' => static function (mixed $response) use ($limit): void {
                        if ($response instanceof ResponseInterface && (int) $response->getHeaderLine('Content-Length') > $limit) {
                            throw OriginalOrderApiFailed::tooLarge($limit);
                        }
                    },
                    'curl' => [CURLOPT_MAXFILESIZE => $limit],
                ]);
            }
        };

        $pool = new Pool($this->httpClient, $requests(), [
            'concurrency' => max(1, min(16, $concurrency)),
            'fulfilled' => function (ResponseInterface $response, int $orderId) use (&$answers, $onAnswer): void {
                try {
                    $answers[$orderId] = $this->items($response);
                } catch (OriginalOrderApiFailed $e) {
                    $answers[$orderId] = $e;
                }

                if ($onAnswer !== null) {
                    $onAnswer($orderId);
                }
            },
            'rejected' => function (mixed $reason, int $orderId) use (&$answers, $onAnswer): void {
                $answers[$orderId] = self::failureFrom($reason, $this->settings->maxResponseBytes);

                if ($onAnswer !== null) {
                    $onAnswer($orderId);
                }
            },
        ]);

        $pool->promise()->wait();

        return $answers;
    }

    /** @return array{items: list<array<array-key, mixed>>, hash: string} */
    private function items(ResponseInterface $response): array
    {
        $this->assertSuccess($response);
        $raw = (string) $response->getBody();

        if (strlen($raw) > $this->settings->maxResponseBytes) {
            throw OriginalOrderApiFailed::tooLarge($this->settings->maxResponseBytes);
        }

        $decoded = $this->decode($raw);

        if (!array_key_exists('OrderItems', $decoded) || !is_array($decoded['OrderItems'])) {
            // `"OrderItems": null` would otherwise read as "no items" and empty a stored order.
            throw OriginalOrderApiFailed::malformed('the answer carried no "OrderItems" list');
        }

        $this->refuseIfIncomplete($decoded);
        $items = [];

        /** @var mixed $item */
        foreach ($decoded['OrderItems'] as $item) {
            if (!is_array($item)) {
                // Refused rather than skipped: the result replaces a snapshot, so a quietly shorter list
                // would be a quietly deleted line.
                throw OriginalOrderApiFailed::malformed('an entry in "OrderItems" was not an object');
            }

            // Redacted as a record of its own: `data` sits inside each line, where a redaction of the
            // envelope would not reach it.
            $items[] = PaymentSecretRedactor::redact($item);
        }

        return ['items' => $items, 'hash' => hash('sha256', json_encode($items, JSON_THROW_ON_ERROR))];
    }

    private static function failureFrom(mixed $reason, int $limit): OriginalOrderApiFailed
    {
        if ($reason instanceof OriginalOrderApiFailed) {
            return $reason;
        }

        if ($reason instanceof Throwable && $reason->getPrevious() instanceof OriginalOrderApiFailed) {
            return $reason->getPrevious();
        }

        // curl refuses a body past CURLOPT_MAXFILESIZE with error 63.
        if ($reason instanceof RequestException && str_contains($reason->getMessage(), 'cURL error 63')) {
            return OriginalOrderApiFailed::tooLarge($limit);
        }

        // A transport failure: its message quotes the URI, so only the kind is kept.
        return OriginalOrderApiFailed::unreachable();
    }

    private function assertUsable(): void
    {
        if (!$this->settings->isUsable()) {
            throw OriginalOrderApiFailed::notConfigured(implode(' ', $this->settings->problems()));
        }
    }

    /** @param array<string, string> $body */
    private function request(string $url, array $body): RequestInterface
    {
        return $this->requestFactory
            ->createRequest('POST', $url)
            ->withHeader('Authorization', $this->settings->authorizationHeader())
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json')
            ->withBody($this->streamFactory->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
    }

    private function assertSuccess(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();

        if ($status < 200 || $status > 299) {
            throw OriginalOrderApiFailed::fromStatus($status, self::retryAfter($response));
        }
    }

    /** @return array<array-key, mixed> */
    private function decode(string $raw): array
    {
        if ($raw === '') {
            throw OriginalOrderApiFailed::malformed('the answer was empty');
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw OriginalOrderApiFailed::malformed('the answer was not valid JSON');
        }

        if (!is_array($decoded)) {
            throw OriginalOrderApiFailed::malformed('the answer was not a JSON object');
        }

        return $decoded;
    }

    private function readBounded(ResponseInterface $response): string
    {
        $limit = $this->settings->maxResponseBytes;
        $stream = $response->getBody();
        $body = '';

        while (!$stream->eof()) {
            $chunk = $stream->read(self::READ_CHUNK_BYTES);

            if ($chunk === '') {
                break;
            }

            $body .= $chunk;

            if (strlen($body) > $limit) {
                throw OriginalOrderApiFailed::tooLarge($limit);
            }
        }

        return $body;
    }

    /** @param array<array-key, mixed> $decoded */
    private function refuseIfIncomplete(array $decoded): void
    {
        foreach (self::CONTINUATION_KEYS as $key) {
            if (array_key_exists($key, $decoded) && $decoded[$key] !== null && $decoded[$key] !== false) {
                throw OriginalOrderApiFailed::malformed('the answer said it was only part of the result');
            }
        }
    }

    /** `Retry-After` in seconds, when the provider sent a plain number; capped at an hour. */
    private static function retryAfter(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaderLine('Retry-After'));

        return preg_match('/\A\d{1,6}\z/', $value) === 1 ? min(3600, (int) $value) : null;
    }
}
