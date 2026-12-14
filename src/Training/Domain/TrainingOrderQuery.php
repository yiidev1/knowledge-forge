<?php

declare(strict_types=1);

namespace App\Training\Domain;

use DateTimeImmutable;
use DateTimeZone;

use function in_array;
use function is_scalar;
use function max;
use function preg_match;
use function trim;

/**
 * The listing's filters, read once from the query string and validated here.
 *
 * Every value that reaches SQL comes out of this class typed and bounded: a store and an order number
 * are digits, dates are real calendar dates, the page size is one of three. Anything else is treated as
 * "no filter" rather than an error, so a stale bookmark still opens the page.
 */
final readonly class TrainingOrderQuery
{
    public const PAGE_SIZES = [25, 50, 100];
    public const DEFAULT_PAGE_SIZE = 25;

    private function __construct(
        public OrderSource $source,
        public ?int $store,
        public ?string $type,
        public ?int $orderNumber,
        public ?string $dateFrom,
        public ?string $dateTo,
        public int $page,
        public int $perPage,
        /** Unix seconds bounding the creation time, from the two dates in the application's timezone. */
        public ?int $createdFrom,
        public ?int $createdBefore,
        /** The Agent and Trainee Panels' status filter; null everywhere else (it is not read from the request here). */
        public ?TrainingProgressFilter $progress = null,
        /** The administrators' Attempts filter; null everywhere else (it is not read from the request here). */
        public ?OrderAttemptsFilter $attempts = null,
    ) {}

    /** @param array<array-key, mixed> $params */
    public static function fromRequest(array $params, DateTimeZone $zone): self
    {
        $from = self::date($params['date_from'] ?? null);
        $to = self::date($params['date_to'] ?? null);

        $perPage = self::int($params['per_page'] ?? null);
        $perPage = $perPage !== null && in_array($perPage, self::PAGE_SIZES, true) ? $perPage : self::DEFAULT_PAGE_SIZE;

        return new self(
            OrderSource::fromRequest($params['source'] ?? null),
            self::int($params['store'] ?? null),
            OrderTypeLabel::filter($params['type'] ?? null),
            self::int($params['order'] ?? null),
            $from,
            $to,
            max(1, self::int($params['page'] ?? null) ?? 1),
            $perPage,
            $from === null ? null : (new DateTimeImmutable($from . ' 00:00:00', $zone))->getTimestamp(),
            $to === null ? null : (new DateTimeImmutable($to . ' 00:00:00', $zone))->modify('+1 day')->getTimestamp(),
        );
    }

    public function withPage(int $page): self
    {
        return new self(
            $this->source,
            $this->store,
            $this->type,
            $this->orderNumber,
            $this->dateFrom,
            $this->dateTo,
            max(1, $page),
            $this->perPage,
            $this->createdFrom,
            $this->createdBefore,
            $this->progress,
            $this->attempts,
        );
    }

    /** The same filters, narrowed to the orders where one person stands at `$progress` (null: not narrowed). */
    public function withProgress(?TrainingProgressFilter $progress): self
    {
        return new self(
            $this->source,
            $this->store,
            $this->type,
            $this->orderNumber,
            $this->dateFrom,
            $this->dateTo,
            $this->page,
            $this->perPage,
            $this->createdFrom,
            $this->createdBefore,
            $progress,
            $this->attempts,
        );
    }

    /** The same filters, narrowed by whether anybody has trained on the order (null: not narrowed). */
    public function withAttempts(?OrderAttemptsFilter $attempts): self
    {
        return new self(
            $this->source,
            $this->store,
            $this->type,
            $this->orderNumber,
            $this->dateFrom,
            $this->dateTo,
            $this->page,
            $this->perPage,
            $this->createdFrom,
            $this->createdBefore,
            $this->progress,
            $attempts,
        );
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    /**
     * The query string that reproduces these filters (page left out — the caller adds it).
     *
     * @return array<string, string|int>
     */
    public function toParams(): array
    {
        $params = ['source' => $this->source->value];

        foreach ([
            'store' => $this->store,
            'type' => $this->type,
            'order' => $this->orderNumber,
            'date_from' => $this->dateFrom,
            'date_to' => $this->dateTo,
            'training' => $this->progress?->progress->value,
            'attempts' => $this->attempts?->value,
        ] as $key => $value) {
            if ($value !== null) {
                $params[$key] = $value;
            }
        }

        if ($this->perPage !== self::DEFAULT_PAGE_SIZE) {
            $params['per_page'] = $this->perPage;
        }

        return $params;
    }

    private static function int(mixed $raw): ?int
    {
        if (!is_scalar($raw)) {
            return null;
        }

        $value = trim((string) $raw);

        return preg_match('/\A[1-9]\d{0,17}\z/', $value) === 1 ? (int) $value : null;
    }

    private static function date(mixed $raw): ?string
    {
        if (!is_scalar($raw)) {
            return null;
        }

        $value = trim((string) $raw);

        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : null;
    }
}
