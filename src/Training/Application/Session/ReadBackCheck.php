<?php

declare(strict_types=1);

namespace App\Training\Application\Session;

use function array_keys;
use function array_reverse;
use function array_unique;
use function array_values;
use function array_slice;
use function count;
use function explode;
use function fmod;
use function implode;
use function in_array;
use function is_array;
use function is_numeric;
use function is_scalar;
use function is_string;
use function max;
use function mb_substr;
use function min;
use function preg_replace;
use function preg_replace_callback;
use function sprintf;
use function str_ends_with;
use function str_replace;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function trim;
use function usort;

/**
 * The customer's own food order against the employee's read-back, compared by this application. Used by the AI
 * customer that Google Gemini voices: it calls the `check_read_back` tool before it answers a read-back.
 *
 * Why: on live calls (2026-12-09) Gemini corrected every wrong quantity and size in a read-back (7 of 7) but named
 * only half of what was LEFT OUT (4 of 8). The shared instructions already ask for both, and asking more firmly
 * did not help, so the comparison is taken off the model. The model only reports what the employee SAID (the
 * tool's arguments). This class compares that with the order the attempt already holds (its version 2 scenario)
 * and answers with what the customer should correct.
 *
 * It never touches the trainee's order or the score: the customer still says the corrections out loud and the
 * trainee still enters them. It covers food only. The five private details (name, phone, address, pickup or
 * delivery, payment) stay the customer's own judgement, as the shared instructions say. Following section 5 of
 * those instructions, a partial read-back is checked for WRONG things only; what was left out counts only in a
 * read-back of the whole order.
 *
 * The matching is word-based and deliberately lenient. When in doubt it counts as a match, because an unneeded
 * correction would be worse than the model's own judgement. Words are compared as counts, so "add egg" and
 * "egg roll" are two facts, not one.
 */
final class ReadBackCheck
{
    public const TOOL = 'check_read_back';

    public const DESCRIPTION = 'Call this right after the employee reads your order back to you (the whole order or part of it, '
        . 'for example "So that\'s …, is that right?"), BEFORE you answer them. Fill it with exactly what the EMPLOYEE said, '
        . 'as they said it: each item with its quantity and every size, choice, side, extra and instruction they mentioned, '
        . 'each detail as its own entry. Never fix, complete or add anything from your own order: what they did not say is '
        . 'simply not in it. Its answer tells you what to correct. Only for read-backs, not for single questions such as "what size?".';

    private const MAX_ITEMS = 40;
    private const MAX_DETAILS = 20;
    private const MAX_TEXT = 160;

    /** Words that never decide a fact. */
    private const STOP = [
        'with' => true, 'and' => true, 'the' => true, 'a' => true, 'an' => true, 'of' => true, 'on' => true, 'in' => true,
        'for' => true, 'to' => true, 'please' => true, 'order' => true, 'piece' => true, 'pc' => true, 'add' => true,
        'added' => true, 'combo' => true, 'combination' => true, 'side' => true, 'plus' => true, 'also' => true,
        'some' => true, 'my' => true, 'it' => true, 'that' => true, 'those' => true, 'them' => true, 'each' => true,
        'x' => true, 'size' => true, 'just' => true, 'all' => true, 'over' => true, 'dish' => true, 'main' => true,
        'choice' => true, 'style' => true, 'instruction' => true, 'special' => true, 'make' => true, 'made' => true,
    ];

    /** Spellings of the same thing (abbreviations, number words, a common menu typo). */
    private const SAME = [
        'pt' => 'pint', 'qt' => 'quart', 'sm' => 'small', 'sml' => 'small', 'lg' => 'large', 'lrg' => 'large',
        'lge' => 'large', 'med' => 'medium', 'md' => 'medium', 'reg' => 'regular', 'veggie' => 'veg', 'veggies' => 'veg', 'veggy' => 'veg', 'vegetable' => 'veg',
        'vegatable' => 'veg', 'fr' => 'fried rice', 'not' => 'no', 'without' => 'no', 'xtra' => 'extra',
        'barbecue' => 'bbq', 'barbeque' => 'bbq', 'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4',
        'five' => '5', 'six' => '6', 'seven' => '7', 'eight' => '8', 'nine' => '9', 'ten' => '10', 'eleven' => '11',
        'twelve' => '12',
    ];

    /**
     * The tool's parameters (Gemini function-declaration schema).
     *
     * @return array<string, mixed>
     */
    public static function parameters(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'items' => [
                    'type' => 'ARRAY',
                    'description' => 'Every item the employee read back, in their order.',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'name' => ['type' => 'STRING', 'description' => 'The item as the employee named it.'],
                            'quantity' => ['type' => 'INTEGER', 'description' => 'How many the employee said; 0 if they said no number.'],
                            'details' => [
                                'type' => 'ARRAY',
                                'items' => ['type' => 'STRING'],
                                'description' => 'Each size, choice, side, extra or instruction the employee said for this item, one per entry.',
                            ],
                        ],
                        'required' => ['name', 'quantity', 'details'],
                    ],
                ],
                'whole_order' => ['type' => 'BOOLEAN', 'description' => 'true when they read back the whole order, false for only part of it.'],
            ],
            'required' => ['items', 'whole_order'],
        ];
    }

    /**
     * @param array<array-key, mixed> $order the scenario's items (`{qty, name, details}`)
     * @param array<array-key, mixed> $args the tool's arguments (`{items: [{name, quantity, details}], whole_order}`)
     *
     * @return array<string, mixed> the tool's answer to the customer
     */
    public static function compare(array $order, array $args): array
    {
        $expected = self::expected($order);
        $heard = self::heard($args['items'] ?? null);
        $whole = ($args['whole_order'] ?? false) === true || ($args['whole_order'] ?? null) === 'true';

        // Pair each heard item with the order item it names: the best pairs first, each item used once.
        $pairs = [];
        foreach ($expected as $e => $item) {
            foreach ($heard as $h => $said) {
                $score = self::pairScore($item, $said);
                if ($score !== null) {
                    $pairs[] = [$score, $e, $h];
                }
            }
        }
        usort($pairs, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        $matchOf = [];
        $usedHeard = [];
        foreach ($pairs as [, $e, $h]) {
            if (!isset($matchOf[$e]) && !isset($usedHeard[$h])) {
                $matchOf[$e] = $h;
                $usedHeard[$h] = true;
            }
        }

        // A side or combination read back as an item of its own ("…, and roast pork fried rice") belongs to the item
        // whose option it names: its words join that item's details.
        foreach ($heard as $h => $said) {
            if (isset($usedHeard[$h])) {
                continue;
            }
            $owner = self::ownerOf($said, $expected);
            if ($owner !== null && isset($matchOf[$owner])) {
                $heard[$matchOf[$owner]]['details'][] = ['text' => $said['name'], 'words' => self::words($said['name'])];
                $usedHeard[$h] = true;
            }
        }

        $corrections = [];
        $problemItems = [];
        foreach ($expected as $e => $item) {
            if (!isset($matchOf[$e])) {
                if ($whole) {
                    $corrections[] = sprintf('They left out %s × %s.', self::number($item['qty']), $item['name']);
                    $problemItems[$e] = true;
                }

                continue;
            }

            $said = $heard[$matchOf[$e]];
            $before = count($corrections);
            if ($said['quantity'] > 0 && (float) $said['quantity'] !== (float) $item['qty']) {
                $corrections[] = sprintf('%s: you want %s, not %d.', $item['name'], self::number($item['qty']), $said['quantity']);
            } elseif ($said['quantity'] === 0 && $whole && (float) $item['qty'] > 1) {
                $corrections[] = sprintf('%s: you want %s (they did not say how many).', $item['name'], self::number($item['qty']));
            }
            [$missing, $wrong] = self::details($item, $said);
            foreach ($wrong as $text) {
                $corrections[] = sprintf('%s: they said "%s", which you did not ask for.', $item['name'], $text);
            }
            if ($whole) {
                foreach ($missing as $text) {
                    $corrections[] = sprintf('%s: they left out "%s".', $item['name'], $text);
                }
            }
            if (count($corrections) > $before) {
                $problemItems[$e] = true;
            }
        }

        foreach ($heard as $h => $said) {
            if (!isset($usedHeard[$h]) && !self::isPartOfAnItem($said, $expected)) {
                $corrections[] = sprintf('They said "%s", which you did not order.', $said['name']);
            }
        }

        $food = ' This check covers the food only: correct your name, phone, address, pickup or delivery, or payment only if they said one of them wrong.';
        if ($corrections === []) {
            return [
                'matches' => true,
                'say' => ($whole ? 'Everything they read back matches your food order: confirm it briefly ("Yes, that\'s right.").' : 'What they read back is right: confirm it briefly.') . $food,
            ];
        }

        $yours = [];
        foreach (array_keys($problemItems) as $e) {
            $item = $expected[$e];
            $options = [];
            foreach ($item['options'] as $option) {
                $options[] = $option['text'];
            }
            $yours[] = self::number($item['qty']) . ' × ' . $item['name'] . ($options === [] ? '' : ' — ' . implode('; ', $options));
        }

        return [
            'matches' => false,
            'corrections' => $corrections,
            'your_items' => $yours,
            'say' => 'Answer the employee now in ONE short, natural reply, in your own words, that corrects EVERY point in corrections '
                . '(for example "Actually, I wanted two small Chicken Lo Mein, extra spicy, and an egg roll with the Sweet and Sour Chicken."). '
                . 'Do not read a list out, never mention a check, and add nothing else.' . $food,
        ];
    }

    /**
     * @param array<array-key, mixed> $order
     *
     * @return list<array{name: string, qty: int|float, words: list<string>, options: list<array{text: string, words: list<string>}>}>
     */
    private static function expected(array $order): array
    {
        $items = [];
        foreach ($order as $item) {
            if (!is_array($item) || !is_scalar($item['name'] ?? null) || trim((string) $item['name']) === '') {
                continue;
            }
            $qty = is_numeric($item['qty'] ?? null) ? (float) $item['qty'] : 1.0;
            $qty = $qty <= 0 ? 1 : (fmod($qty, 1.0) === 0.0 ? (int) $qty : $qty);
            $options = [];
            foreach ((array) ($item['details'] ?? []) as $detail) {
                if (!is_string($detail) || trim($detail) === '') {
                    continue;
                }
                // "Attribute: Option" → the option; "2 × Extra Ketchup" → "Extra Ketchup" (counts of extras are not checked).
                $at = strpos($detail, ': ');
                $text = trim($at === false ? $detail : substr($detail, $at + 2));
                $text = rtrim(trim((string) preg_replace('/^\d+(\.\d+)?\s*×\s*/u', '', $text)), ' .,;!');
                $words = self::words($text);
                if ($words !== []) {
                    $options[] = ['text' => self::spelledOut($text), 'words' => $words];
                }
            }
            $name = trim((string) $item['name']);
            $items[] = ['name' => $name, 'qty' => $qty, 'words' => array_values(array_unique(self::words($name))), 'options' => $options];
        }

        return $items;
    }

    /**
     * @return list<array{name: string, quantity: int, words: list<string>, details: list<array{text: string, words: list<string>}>}>
     */
    private static function heard(mixed $items): array
    {
        $out = [];
        foreach (is_array($items) ? array_slice($items, 0, self::MAX_ITEMS) : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = is_scalar($item['name'] ?? null) ? trim(mb_substr((string) $item['name'], 0, self::MAX_TEXT)) : '';
            $details = [];
            $said = $item['details'] ?? null;
            foreach (is_array($said) ? array_slice($said, 0, self::MAX_DETAILS) : [] as $detail) {
                if (is_scalar($detail) && trim((string) $detail) !== '') {
                    $text = trim(mb_substr((string) $detail, 0, self::MAX_TEXT));
                    $details[] = ['text' => $text, 'words' => self::words($text)];
                }
            }
            if ($name === '' && $details === []) {
                continue;
            }
            $quantity = is_numeric($item['quantity'] ?? null) ? max(0, min(999, (int) $item['quantity'])) : 0;
            $out[] = ['name' => $name, 'quantity' => $quantity, 'words' => array_values(array_unique(self::words($name))), 'details' => $details];
        }

        return $out;
    }

    /**
     * How well a heard item fits an order item, or null when it is not that item at all: most of the shorter
     * name's words must be in the other one; the details and the quantity break ties between similar items.
     *
     * @param array{name: string, qty: int|float, words: list<string>, options: list<array{text: string, words: list<string>}>} $item
     * @param array{name: string, quantity: int, words: list<string>, details: list<array{text: string, words: list<string>}>} $said
     */
    private static function pairScore(array $item, array $said): ?float
    {
        $common = count(self::common($item['words'], $said['words']));
        $shorter = min(count($item['words']), count($said['words']));
        if ($common === 0 || $shorter === 0 || $common / $shorter < 0.6) {
            return null;
        }
        $union = count($item['words']) + count($said['words']) - $common;
        $detailFit = 0.0;
        if ($item['options'] !== []) {
            $saidWords = [];
            foreach ($said['details'] as $detail) {
                $saidWords = [...$saidWords, ...$detail['words']];
            }
            $hits = 0;
            foreach ($item['options'] as $option) {
                $hits += count(self::common($option['words'], $saidWords)) > 0 ? 1 : 0;
            }
            $detailFit = $hits / count($item['options']);
        }

        return $common / $shorter + $common / $union + 0.5 * $detailFit + ((float) $said['quantity'] === (float) $item['qty'] ? 0.2 : 0.0);
    }

    /**
     * The order item's options the employee did not say, and what they said that is none of them.
     *
     * Every word they said for the item goes into a pool (with its count); each option takes the
     * words it needs (see take()). A size or choice folded into the item's name ("large plain fried rice")
     * counts too. A detail none of whose words was taken is something the customer did not ask for, unless it only
     * repeats the item's name or a number.
     *
     * @param array{name: string, qty: int|float, words: list<string>, options: list<array{text: string, words: list<string>}>} $item
     * @param array{name: string, quantity: int, words: list<string>, details: list<array{text: string, words: list<string>}>} $said
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function details(array $item, array $said): array
    {
        $pool = [];
        foreach ($said['details'] as $d => $detail) {
            foreach ($detail['words'] as $word) {
                $pool[] = ['from' => $d, 'word' => $word, 'used' => false];
            }
        }
        foreach ($said['words'] as $word) {
            if (!in_array($word, $item['words'], true)) {
                $pool[] = ['from' => -1, 'word' => $word, 'used' => false];
            }
        }

        // Longest options first keeps "egg roll" from being read as "add egg"; shortest first lets "chicken lo mein"
        // and "no veggies in the lo mein" share the one "lo mein" said. The order that explains more is kept.
        $longest = $item['options'];
        usort(
            $longest,
            /**
             * @param array{text: string, words: list<string>} $a
             * @param array{text: string, words: list<string>} $b
             */
            static fn(array $a, array $b): int => count($b['words']) <=> count($a['words']),
        );
        [$missing, $taken] = self::take($longest, $pool);
        [$missingShort, $takenShort] = self::take(array_reverse($longest), $pool);
        if (count($missingShort) < count($missing)) {
            [$missing, $taken] = [$missingShort, $takenShort];
        }
        $pool = $taken;

        $wrong = [];
        $known = $item['words'];
        $known[] = (string) $item['qty'];
        foreach ($said['details'] as $d => $detail) {
            $taken = false;
            foreach ($pool as $entry) {
                if ($entry['from'] === $d && $entry['used']) {
                    $taken = true;
                    break;
                }
            }
            $extra = [];
            foreach ($detail['words'] as $word) {
                if (!in_array($word, $known, true)) {
                    $extra[] = $word;
                }
            }
            if (!$taken && $extra !== [] && !self::onlyNumbers($extra)) {
                $wrong[] = $detail['text'];
            }
        }

        return [$missing, $wrong];
    }

    /**
     * Each option in turn takes the words it needs from the pool: all of them, or at least half of an option of
     * three words or more ("pork fried rice" for "Roast Pork fried rice").
     *
     * @param list<array{text: string, words: list<string>}> $options
     * @param array<int, array{from: int, word: string, used: bool}> $pool
     *
     * @return array{0: list<string>, 1: array<int, array{from: int, word: string, used: bool}>}
     */
    private static function take(array $options, array $pool): array
    {
        $missing = [];
        foreach ($options as $option) {
            $found = [];
            foreach ($option['words'] as $word) {
                foreach ($pool as $k => $entry) {
                    if (!$entry['used'] && $entry['word'] === $word && !in_array($k, $found, true)) {
                        $found[] = $k;
                        break;
                    }
                }
            }
            $need = count($option['words']);
            if (count($found) === $need || ($need >= 3 && count($found) * 2 >= $need)) {
                foreach ($found as $k) {
                    $pool[$k]['used'] = true;
                }
            } else {
                $missing[] = $option['text'];
            }
        }

        return [$missing, $pool];
    }

    /**
     * The order item one of whose options a heard "item" names (a side or combination named on its own), if any.
     *
     * @param array{name: string, quantity: int, words: list<string>, details: list<array{text: string, words: list<string>}>} $said
     * @param list<array{name: string, qty: int|float, words: list<string>, options: list<array{text: string, words: list<string>}>}> $expected
     */
    private static function ownerOf(array $said, array $expected): ?int
    {
        foreach ($expected as $e => $item) {
            foreach ($item['options'] as $option) {
                if ($said['words'] !== [] && count(self::common($said['words'], $option['words'])) * 2 >= count($said['words'])) {
                    return $e;
                }
            }
        }

        return null;
    }

    /**
     * A heard "item" that is really a part of an ordered item, so it is not an item the customer did not order.
     *
     * @param array{name: string, quantity: int, words: list<string>, details: list<array{text: string, words: list<string>}>} $said
     * @param list<array{name: string, qty: int|float, words: list<string>, options: list<array{text: string, words: list<string>}>}> $expected
     */
    private static function isPartOfAnItem(array $said, array $expected): bool
    {
        return $said['words'] === [] || self::ownerOf($said, $expected) !== null;
    }

    /**
     * The words that decide a fact: lower case, singular, abbreviations and number words spelled one way, filler
     * dropped. A repeated word stays repeated ("add egg, egg roll" holds two eggs).
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $text = strtolower($text);
        $text = str_replace(['&', 'w/', '×'], [' and ', ' with ', ' x '], $text);
        $text = (string) preg_replace('/\bw\.\s*/', ' with ', $text);
        $text = (string) preg_replace('/[^a-z0-9]+/', ' ', $text);
        $words = [];
        foreach (explode(' ', $text) as $raw) {
            if ($raw === '') {
                continue;
            }
            foreach (explode(' ', self::SAME[$raw] ?? $raw) as $word) {
                $word = self::singular($word);
                $word = self::SAME[$word] ?? $word;
                if (!isset(self::STOP[$word])) {
                    $words[] = $word;
                }
            }
        }

        return $words;
    }

    /** A menu abbreviation as the customer would say it ("Lg" → "Large"). */
    private static function spelledOut(string $text): string
    {
        return (string) preg_replace_callback(
            '/\b(lg|lrg|sm|pt|qt|med)\b\.?/i',
            static fn(array $m): string => ['lg' => 'Large', 'lrg' => 'Large', 'sm' => 'Small', 'pt' => 'Pint', 'qt' => 'Quart', 'med' => 'Medium'][strtolower($m[1])],
            $text,
        );
    }

    private static function singular(string $word): string
    {
        if (strlen($word) > 3 && str_ends_with($word, 'ies')) {
            return substr($word, 0, -3) . 'y';
        }
        if (strlen($word) > 3 && str_ends_with($word, 's') && !str_ends_with($word, 'ss')) {
            return substr($word, 0, -1);
        }

        return $word;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     *
     * @return list<string>
     */
    private static function common(array $a, array $b): array
    {
        $out = [];
        foreach ($a as $word) {
            if (in_array($word, $b, true)) {
                $out[] = $word;
            }
        }

        return $out;
    }

    /** @param list<string> $words */
    private static function onlyNumbers(array $words): bool
    {
        foreach ($words as $word) {
            if (!is_numeric($word)) {
                return false;
            }
        }

        return true;
    }

    private static function number(int|float $qty): string
    {
        return fmod((float) $qty, 1.0) === 0.0 ? (string) (int) $qty : (string) $qty;
    }
}
