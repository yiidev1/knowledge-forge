<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use App\Training\Domain\SyncDateRange;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The Original Order sync range: inclusive dates, never in the future, never longer than Order58 serves.
 *
 * Order58 answers seven inclusive dates and refuses eight (HTTP 400), measured on 2026-12-04. The same
 * rule runs in the browser, but only this one decides.
 */
final class SyncDateRangeTest extends TestCase
{
    private const MAX = 7;

    public function testOneDateIsARange(): void
    {
        [$range, $error] = SyncDateRange::create('2026-12-01', '2026-12-01', self::MAX, $this->today());

        self::assertNull($error);
        self::assertNotNull($range);
        self::assertSame('2026-12-01', $range->from);
        self::assertSame('2026-12-01', $range->to);
        self::assertSame('2026-12-01', $range->label());
    }

    public function testSevenInclusiveDatesAreAccepted(): void
    {
        [$range, $error] = SyncDateRange::create('2026-11-28', '2026-12-04', self::MAX, $this->today());

        self::assertNull($error);
        self::assertSame('2026-11-28 to 2026-12-04', $range?->label());
    }

    public function testEightInclusiveDatesAreRefused(): void
    {
        [$range, $error] = SyncDateRange::create('2026-11-27', '2026-12-04', self::MAX, $this->today());

        self::assertNull($range);
        self::assertStringContainsString('at most 7 calendar dates', (string) $error);
        self::assertStringContainsString('covers 8', (string) $error);
    }

    public function testTheLimitIsConfigurable(): void
    {
        [$range] = SyncDateRange::create('2026-12-01', '2026-12-03', 3, $this->today());
        [$refused] = SyncDateRange::create('2026-12-01', '2026-12-04', 3, $this->today());

        self::assertNotNull($range);
        self::assertNull($refused);
    }

    public function testAnEndBeforeTheStartIsRefused(): void
    {
        [$range, $error] = SyncDateRange::create('2026-12-03', '2026-12-02', self::MAX, $this->today());

        self::assertNull($range);
        self::assertSame('End date cannot be before the start date.', $error);
    }

    public function testAFutureEndIsRefused(): void
    {
        [$range, $error] = SyncDateRange::create('2026-12-04', '2026-12-05', self::MAX, $this->today());

        self::assertNull($range);
        self::assertSame('End date cannot be in the future.', $error);
    }

    /** @dataProvider malformedDates */
    public function testMalformedDatesAreRefused(string $from, string $to): void
    {
        [$range, $error] = SyncDateRange::create($from, $to, self::MAX, $this->today());

        self::assertNull($range);
        self::assertNotNull($error);
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformedDates(): iterable
    {
        yield 'empty start' => ['', '2026-12-01'];
        yield 'empty end' => ['2026-12-01', ''];
        yield 'impossible day' => ['2026-02-31', '2026-03-01'];
        yield 'not a date' => ['yesterday', '2026-12-01'];
        yield 'american order' => ['12/01/2026', '2026-12-01'];
        yield 'trailing text' => ['2026-12-01x', '2026-12-01'];
    }

    private function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-04 10:00:00');
    }
}
