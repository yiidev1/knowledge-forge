<?php

declare(strict_types=1);

namespace App\Training\Domain;

use function is_string;

/**
 * The administrators' "Attempts" filter on the order list: whether anybody has trained on an order, by the same
 * counting as the Results column beside it (an attempt counts once its call started, or it was completed).
 */
enum OrderAttemptsFilter: string
{
    case Attempts = 'any';
    case Results = 'results';
    case None = 'none';

    public static function fromRequest(mixed $raw): ?self
    {
        return is_string($raw) ? self::tryFrom($raw) : null;
    }

    public function label(): string
    {
        return match ($this) {
            self::Attempts => 'With attempts',
            self::Results => 'With results',
            self::None => 'No attempts yet',
        };
    }
}
