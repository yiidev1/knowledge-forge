<?php

declare(strict_types=1);

namespace App\TrainingReports\Web;

use App\Training\Domain\CallRecording;
use App\Training\Infrastructure\CallRecordingStore;
use App\Training\Infrastructure\DbCallRecordingRepository;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use App\Shared\Domain\Clock\ClockInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Router\HydratorAttribute\RouteArgument;

use function filemtime;
use function filesize;
use function max;
use function min;
use function preg_match;
use function sprintf;
use function trim;

/**
 * GET /admin/ai-training-reports/recording/{recordingId} — a training call recording for an administrator: streamed
 * from its private file with range requests (so the player can seek), `?download=1` as an attachment.
 *
 * Administrators only — the route sits in the administrator group, like every report. The file is found through
 * the recording's row and {@see CallRecordingStore::pathFor()} (no path is ever taken from the request), and every
 * failure — unknown id, nothing playable yet, a missing file — is the same 404, so a response tells nothing about
 * which one it was. The same range and caching posture as the Audio to Text module's file endpoints.
 */
final readonly class RecordingAction
{
    public function __construct(
        private DbCallRecordingRepository $recordings,
        private CallRecordingStore $store,
        private ResponseFactoryInterface $responseFactory,
        private ClockInterface $clock,
    ) {}

    public function __invoke(#[RouteArgument] string $recordingId, ServerRequestInterface $request): ResponseInterface
    {
        $recording = $this->recordings->findByPublicId($recordingId);
        // One its page never closed is closed first (made seekable; partial or failed) — see closeIfStale().
        $recording = $recording === null ? null : $this->recordings->closeIfStale($recording, $this->clock->now());
        $path = $recording === null ? null : $this->store->pathFor($recording->fileName);
        $size = $path === null ? false : @filesize($path);

        if ($recording === null || $path === null || $size === false || $size <= 0 || !$recording->playable($this->clock->now(), CallRecording::STALE_SECONDS)) {
            return $this->responseFactory->createResponse(404)->withHeader('Content-Type', 'text/plain; charset=utf-8')->withBody(Utils::streamFor('Not found.'));
        }

        $etag = sprintf('W/"%d-%d"', $size, (int) @filemtime($path));
        $download = ($request->getQueryParams()['download'] ?? '') === '1';
        $name = sprintf('training-call-%s-%d.webm', $recording->publicId, $recording->call);
        $base = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'audio/webm')
            ->withHeader('Accept-Ranges', 'bytes')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('ETag', $etag)
            ->withHeader('Content-Disposition', ($download ? 'attachment' : 'inline') . '; filename="' . $name . '"');

        if (trim($request->getHeaderLine('If-None-Match')) === $etag) {
            return $base->withStatus(304)->withHeader('Content-Length', '0');
        }

        $stream = Utils::streamFor(Utils::tryFopen($path, 'rb'));
        $range = trim($request->getHeaderLine('Range'));

        if ($range === '' || $download) {
            return $base->withHeader('Content-Length', (string) $size)->withBody($stream);
        }

        // One range: "bytes=a-b", "bytes=a-" or "bytes=-n". Anything else is answered as unsatisfiable.
        if (preg_match('/\Abytes=(\d*)-(\d*)\z/', $range, $m) !== 1) {
            return $base->withStatus(416)->withHeader('Content-Range', 'bytes */' . $size)->withHeader('Content-Length', '0');
        }

        $from = $m[1];
        $to = $m[2] ?? '';

        if ($from === '' && $to === '') {
            return $base->withStatus(416)->withHeader('Content-Range', 'bytes */' . $size)->withHeader('Content-Length', '0');
        }

        $start = $from === '' ? max(0, $size - (int) $to) : (int) $from;
        $end = $from === '' || $to === '' ? $size - 1 : min($size - 1, (int) $to);

        if ($start > $end || $start >= $size) {
            return $base->withStatus(416)->withHeader('Content-Range', 'bytes */' . $size)->withHeader('Content-Length', '0');
        }

        return $base->withStatus(206)
            ->withHeader('Content-Range', sprintf('bytes %d-%d/%d', $start, $end, $size))
            ->withHeader('Content-Length', (string) ($end - $start + 1))
            ->withBody(new LimitStream($stream, $end - $start + 1, $start));
    }
}
