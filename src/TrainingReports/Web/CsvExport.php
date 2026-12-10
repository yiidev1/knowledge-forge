<?php

declare(strict_types=1);

namespace App\TrainingReports\Web;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;

use function fopen;
use function fputcsv;
use function fwrite;
use function is_numeric;
use function preg_match;
use function preg_replace;
use function rewind;

/**
 * A report as a CSV download (opens in Excel; UTF-8 with a byte-order mark). There was no export in the application
 * to reuse, so this is the smallest one that is safe:
 *
 * - rows are written to a temporary stream as they come (memory, then disk past 2 MB), so a long export never holds
 *   its rows in PHP arrays — the attempts export reads its rows in keyset chunks;
 * - a text cell that starts like a formula (`=`, `+`, `-`, `@`, tab, carriage return) is prefixed with `'`, so a
 *   spreadsheet never runs it; numbers are left as numbers;
 * - `no-store`, `nosniff`, and a file name built only from fixed words and dates.
 */
final readonly class CsvExport
{
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
    ) {}

    /**
     * @param list<string> $header
     * @param iterable<list<string|int|float|null>> $rows
     */
    public function respond(string $name, array $header, iterable $rows): ResponseInterface
    {
        $handle = fopen('php://temp/maxmemory:2097152', 'w+');

        if ($handle === false) {
            throw new RuntimeException('Could not open a temporary stream for the export.');
        }

        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $header, ',', '"', '');

        foreach ($rows as $row) {
            $cells = [];
            foreach ($row as $cell) {
                $cells[] = self::cell($cell);
            }
            fputcsv($handle, $cells, ',', '"', '');
        }

        rewind($handle);
        $filename = (string) preg_replace('/[^a-z0-9._-]+/', '-', $name) . '.csv';

        return $this->responseFactory
            ->createResponse(200)
            ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'no-store, private')
            ->withBody($this->streamFactory->createStreamFromResource($handle));
    }

    /** One cell, safe to open in a spreadsheet. */
    public static function cell(string|int|float|null $value): string
    {
        if ($value === null) {
            return '';
        }

        $text = (string) $value;

        if (!is_numeric($text) && preg_match('/\A[=+\-@\t\r]/', $text) === 1) {
            return "'" . $text;
        }

        return $text;
    }
}
