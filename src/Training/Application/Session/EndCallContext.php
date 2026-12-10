<?php

declare(strict_types=1);

namespace App\Training\Application\Session;

use function array_filter;
use function array_map;
use function array_slice;
use function implode;
use function in_array;
use function is_array;
use function is_scalar;
use function mb_strtolower;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function str_ends_with;
use function str_replace;
use function strlen;
use function substr;

/**
 * Whether an AI customer's wish to hang up fits the conversation (owner, 2026-12-10) — the call ends like a real one:
 *  - the employee said plainly that the call is ending ("I have to end the call", "we're closing", "I need to go") →
 *    always (a real customer accepts it);
 *  - the employee wrapped up (a goodbye, "have a nice day", the ready time, "your order is in"…) AND either the
 *    customer has said every item of its order, or it already objected once ("Oh, wait — I haven't placed my order
 *    yet.") and the employee still ends the call → yes.
 * No Practice Order is needed for the CALL to end (the training still waits for it). Anything else gets one check
 * first (see SessionController::tool).
 *
 * Deterministic and lenient: one distinctive word of an item's name in anything the customer said counts as that item
 * being mentioned (transcripts shorten and glue words); the employee's latest line is matched against common phrases.
 */
final class EndCallContext
{
    /** Words that say nothing about WHICH item (sizes, options, filler). */
    private const COMMON = [
        'with', 'and', 'the', 'for', 'add', 'extra', 'side', 'sides', 'plain', 'combo', 'combination', 'order', 'piece',
        'pcs', 'large', 'small', 'medium', 'regular', 'pint', 'quart', 'size', 'style', 'special', 'house', 'one', 'two',
        'three', 'four', 'six', 'eight', 'ten', 'twelve', 'dozen', 'half', 'whole', 'item', 'new', 'hot', 'cold',
    ];

    private const WRAP_UP = '/\b(?:good\s*-?\s*bye|bye(?:-bye)?|have a (?:nice|good|great|wonderful|lovely|blessed) (?:day|night|evening|one|weekend)'
        . '|take care|thanks? (?:you )?for (?:calling|your order|ordering|choosing)|see you|talk (?:to you )?(?:later|soon)|all set'
        . '|(?:will|\'ll|should) be (?:ready|there)|ready in|minutes|mins'
        . '|(?:your|the) order(?: is| has been| was|\'s) (?:placed|in|done|complete|completed|submitted|confirmed|ready|on its way))\b/i';

    /** The employee says the call itself is ending — not a question, not a goodbye that could be a slip. */
    private const ENDING = '/\b(?:(?:have|need|got) to (?:go(?! ahead)\b|hang up|end (?:the|this) call)|(?:going|gonna) (?:to )?(?:hang up|end (?:the|this) call)|end (?:the|this) call|hang(?:ing)? up'
        . '|we(?:\'re| are) (?:closing|closed)|(?:the )?(?:store|restaurant|kitchen) is (?:closing|closed)|can(?:\'t|not) take (?:the|this|your|any) order)\b/i';

    /** The customer already told the employee it still has its order. */
    private const OBJECTED = '/\b(?:haven\'?t|have not|didn\'?t|did not)(?: \w+)? (?:placed|ordered|order|given|finished)|still (?:have|need|want)|another item|one more (?:thing|item)|before you go|(?:my|the|whole) order yet\b/i';

    /**
     * @param array<array-key, mixed> $items the scenario's items (each with a `name`)
     * @param list<string> $customerLines everything the customer has said in this call
     */
    public static function concluded(array $items, array $customerLines, string $employeeLatest): bool
    {
        if (self::employeeEndsTheCall($employeeLatest)) {
            return true;
        }

        return self::employeeWrappedUp($employeeLatest)
            && (self::everyItemMentioned($items, $customerLines) || self::customerObjected($customerLines));
    }

    public static function employeeWrappedUp(string $line): bool
    {
        return preg_match(self::WRAP_UP, self::plain($line)) === 1 || self::employeeEndsTheCall($line);
    }

    public static function employeeEndsTheCall(string $line): bool
    {
        return preg_match(self::ENDING, self::plain($line)) === 1;
    }

    /** @param list<string> $customerLines its last two lines: its objection, and perhaps the goodbye just said */
    public static function customerObjected(array $customerLines): bool
    {
        foreach (array_slice($customerLines, -2) as $line) {
            if (preg_match(self::OBJECTED, self::plain($line)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $items
     * @param list<string> $customerLines
     */
    public static function everyItemMentioned(array $items, array $customerLines): bool
    {
        $said = self::words(implode(' ', $customerLines));

        foreach ($items as $item) {
            $name = is_array($item) && is_scalar($item['name'] ?? null) ? (string) $item['name'] : '';
            $distinctive = array_filter(self::words($name), static fn(string $w): bool => strlen($w) >= 3 && !in_array($w, self::COMMON, true));

            if ($distinctive === []) {
                continue; // nothing to recognise it by: it cannot hold the call open
            }

            $found = false;
            foreach ($distinctive as $word) {
                if (in_array($word, $said, true)) {
                    $found = true;
                    break;
                }
            }

            if (!$found) {
                return false;
            }
        }

        return true;
    }

    /** Transcripts write ’ for ' ("haven’t"). */
    private static function plain(string $line): string
    {
        return str_replace(['’', '‘'], "'", $line);
    }

    /** @return list<string> lower-case words, a plural "s" taken off ("ribs" = "rib") */
    private static function words(string $text): array
    {
        $text = preg_replace("/['’]s\\b/u", '', mb_strtolower($text)) ?? '';
        preg_match_all('/[a-z]+/', $text, $m);

        return array_map(static fn(string $w): string => strlen($w) > 3 && str_ends_with($w, 's') && !str_ends_with($w, 'ss') ? substr($w, 0, -1) : $w, $m[0]);
    }
}
