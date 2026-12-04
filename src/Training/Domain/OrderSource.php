<?php

declare(strict_types=1);

namespace App\Training\Domain;

/**
 * Where a listed order came from.
 *
 * Original Orders are what this module synchronises itself; Case Orders are the existing mirror. An order
 * the provider returned through both lives once in each table, and the listing says so rather than
 * picking one.
 */
enum OrderSource: string
{
    case Original = 'original';
    case Case = 'case';
    case All = 'all';

    /** Original Orders unless the request names another source. An unknown value is not an error. */
    public static function fromRequest(mixed $raw): self
    {
        return is_string($raw) ? (self::tryFrom($raw) ?? self::Original) : self::Original;
    }

    /** A source a single order can belong to — never All. */
    public static function ofOrder(mixed $raw): ?self
    {
        $source = is_string($raw) ? self::tryFrom($raw) : null;

        return $source === self::All ? null : $source;
    }

    public function label(): string
    {
        return match ($this) {
            self::Original => 'Original Orders',
            self::Case => 'Case Orders',
            self::All => 'All Orders',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Original => 'Original',
            self::Case => 'Case',
            self::All => 'All',
        };
    }
}
