<?php

declare(strict_types=1);

namespace App\OrderTesting\Application\Comparison;

use App\OrderTesting\Domain\Comparison\NormalizedItem;

use function array_values;
use function is_numeric;
use function rtrim;
use function str_contains;

/**
 * Version 2: genuinely identical lines become one line before the comparison, on BOTH orders — two lines of
 * "1 Egg Roll" are the same food as one line of "2 Egg Roll".
 *
 * Identical means the same product (catalogue id, else name), the same combinations (size …), the same
 * additions and the same instruction (as free text: case, punctuation and filler words forgiven). Anything
 * else stays a separate line: the same product with a different size, extras or a meaningful instruction is
 * a different line, and is compared as one. Quantities are added; the first line's other values are kept.
 */
final class ItemConsolidator
{
    /**
     * @param list<NormalizedItem> $items
     *
     * @return list<NormalizedItem>
     */
    public static function consolidate(array $items): array
    {
        $merged = [];

        foreach ($items as $item) {
            $key = self::key($item);

            if (!isset($merged[$key])) {
                $merged[$key] = $item;

                continue;
            }

            $merged[$key] = self::sum($merged[$key], $item);
        }

        return array_values($merged);
    }

    private static function key(NormalizedItem $item): string
    {
        return ($item->identityKey() ?? 'n:' . $item->matchKey())
            . '|' . (string) $item->combinationSignature
            . '|' . (string) $item->additionSignature
            . '|' . EquivalenceRules::freeText($item->instructions)
            . '|' . ($item->deleted ? 'deleted' : 'live');
    }

    private static function sum(NormalizedItem $a, NormalizedItem $b): NormalizedItem
    {
        $qa = self::quantity($a);
        $qb = self::quantity($b);
        $total = $qa + $qb;
        $text = str_contains((string) $total, '.') ? rtrim(rtrim((string) $total, '0'), '.') : (string) $total;

        return new NormalizedItem(
            name: $a->name,
            sn: $a->sn,
            quantity: (int) $total,
            unitPrice: $a->unitPrice,
            total: null,
            options: $a->options,
            instructions: $a->instructions,
            productId: $a->productId,
            productName: $a->productName,
            quantityText: $text,
            modifierSignature: $a->modifierSignature,
            additions: $a->additions,
            combinations: $a->combinations,
            additionSignature: $a->additionSignature,
            combinationSignature: $a->combinationSignature,
            deleted: $a->deleted,
        );
    }

    private static function quantity(NormalizedItem $item): float
    {
        $text = $item->quantityText ?? ($item->quantity === null ? null : (string) $item->quantity);

        return $text !== null && is_numeric($text) ? (float) $text : 1.0;
    }
}
