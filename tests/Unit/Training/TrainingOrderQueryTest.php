<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use App\Training\Domain\OrderAttemptsFilter;
use App\Training\Domain\OrderSource;
use App\Training\Domain\OrderTypeLabel;
use App\Training\Domain\TrainingOrderQuery;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * What the AI Order Training listing reads from its query string, and what it ignores.
 */
final class TrainingOrderQueryTest extends TestCase
{
    public function testDefaultsAreOriginalOrdersTwentyFiveAPage(): void
    {
        $query = TrainingOrderQuery::fromRequest([], $this->zone());

        self::assertSame(OrderSource::Original, $query->source);
        self::assertNull($query->store);
        self::assertNull($query->type);
        self::assertNull($query->orderNumber);
        self::assertSame(1, $query->page);
        self::assertSame(25, $query->perPage);
        self::assertSame(0, $query->offset());
        self::assertSame(['source' => 'original'], $query->toParams());
    }

    public function testEveryFilterIsRead(): void
    {
        $query = TrainingOrderQuery::fromRequest([
            'source' => 'all',
            'store' => '1731',
            'type' => 'pickup',
            'order' => '16800411',
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-02',
            'page' => '3',
            'per_page' => '50',
        ], $this->zone());

        self::assertSame(OrderSource::All, $query->source);
        self::assertSame(1731, $query->store);
        self::assertSame('pickup', $query->type);
        self::assertSame(16800411, $query->orderNumber);
        self::assertSame(3, $query->page);
        self::assertSame(50, $query->perPage);
        self::assertSame(100, $query->offset());
        self::assertSame([
            'source' => 'all',
            'store' => 1731,
            'type' => 'pickup',
            'order' => 16800411,
            'date_from' => '2026-12-01',
            'date_to' => '2026-12-02',
            'per_page' => 50,
        ], $query->toParams());
    }

    /** Only the administrators' list adds the Attempts filter; the request alone never sets it. It survives paging. */
    public function testTheAttemptsFilterIsAddedByTheAdministratorsListOnly(): void
    {
        $query = TrainingOrderQuery::fromRequest(['attempts' => 'any', 'store' => '7'], $this->zone());
        self::assertNull($query->attempts);
        self::assertSame(['source' => 'original', 'store' => 7], $query->toParams());

        $admin = $query->withAttempts(OrderAttemptsFilter::fromRequest('any'))->withPage(2)->withProgress(null);
        self::assertSame(OrderAttemptsFilter::Attempts, $admin->attempts);
        self::assertSame(['source' => 'original', 'store' => 7, 'attempts' => 'any'], $admin->toParams());
        self::assertNull(OrderAttemptsFilter::fromRequest('many'));
        self::assertNull(OrderAttemptsFilter::fromRequest(['any']));
    }

    /** Both ends are whole days in the application's timezone; the end is exclusive of the next midnight. */
    public function testDatesBecomeAHalfOpenInterval(): void
    {
        $query = TrainingOrderQuery::fromRequest(['date_from' => '2026-12-01', 'date_to' => '2026-12-01'], $this->zone());

        // 2026-12-01 00:00 in New York is 05:00 UTC.
        self::assertSame(1796101200, $query->createdFrom);
        self::assertSame(1796101200 + 86400, $query->createdBefore);
    }

    /** @dataProvider ignoredValues */
    public function testUnusableValuesAreIgnoredRatherThanGuessed(string $key, string $value): void
    {
        $query = TrainingOrderQuery::fromRequest([$key => $value], $this->zone());

        self::assertSame(OrderSource::Original, $query->source);
        self::assertNull($query->store);
        self::assertNull($query->type);
        self::assertNull($query->orderNumber);
        self::assertNull($query->createdFrom);
        self::assertSame(25, $query->perPage);
        self::assertSame(1, $query->page);
    }

    /** @return iterable<string, array{string, string}> */
    public static function ignoredValues(): iterable
    {
        yield 'unknown source' => ['source', 'everything'];
        yield 'store with text' => ['store', '1731 OR 1=1'];
        yield 'unknown type' => ['type', 'drive-thru'];
        yield 'order with text' => ['order', '12a'];
        yield 'impossible date' => ['date_from', '2026-02-31'];
        yield 'page size not offered' => ['per_page', '1000'];
        yield 'page zero' => ['page', '0'];
        yield 'negative page' => ['page', '-4'];
    }

    public function testOrderTypeLabelsReadAsStaffSayThem(): void
    {
        self::assertSame('Pickup', OrderTypeLabel::label('take-out'));
        self::assertSame('Pickup', OrderTypeLabel::label('Take-Out'));
        self::assertSame('Delivery', OrderTypeLabel::label('delivery'));
        self::assertSame('Dine-in', OrderTypeLabel::label('dine-in'));
        self::assertSame('Unknown', OrderTypeLabel::label(null));
        self::assertSame('Unknown', OrderTypeLabel::label('  '));
        self::assertSame('Curbside Pickup', OrderTypeLabel::label('curbside_pickup'));
        self::assertContains('take-out', OrderTypeLabel::rawValuesFor('pickup'));
        self::assertSame([], OrderTypeLabel::rawValuesFor('nonsense'));
    }

    public function testSourceLabels(): void
    {
        self::assertSame(OrderSource::Original, OrderSource::fromRequest(null));
        self::assertSame(OrderSource::Case, OrderSource::fromRequest('case'));
        self::assertSame(OrderSource::All, OrderSource::fromRequest('all'));
    }

    private function zone(): DateTimeZone
    {
        return new DateTimeZone('America/New_York');
    }
}
