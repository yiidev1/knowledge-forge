<?php

declare(strict_types=1);

namespace App\OrderTesting\Application\Comparison;

use function array_filter;
use function ltrim;
use function str_replace;
use function ksort;
use function array_unique;
use function array_map;
use function array_values;
use function explode;
use function implode;
use function in_array;
use function mb_strtolower;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function sort;
use function str_contains;
use function strlen;
use function strtoupper;
use function substr;
use function trim;

/**
 * Version 2's "equivalent information" rules: what counts as the same value although it is written
 * differently. Each rule only forgives formatting — case, punctuation, spacing, a standard abbreviation,
 * word order of a name, filler words in an instruction. A different value always stays different.
 */
final class EquivalenceRules
{
    private const HONORIFICS = ['mr', 'mrs', 'ms', 'miss', 'dr'];

    /** USPS standard street-suffix and direction abbreviations (whole words only). */
    private const STREET_WORDS = [
        'street' => 'st', 'avenue' => 'ave', 'av' => 'ave', 'road' => 'rd', 'boulevard' => 'blvd', 'drive' => 'dr',
        'lane' => 'ln', 'court' => 'ct', 'place' => 'pl', 'terrace' => 'ter', 'circle' => 'cir', 'highway' => 'hwy',
        'parkway' => 'pkwy', 'square' => 'sq', 'turnpike' => 'tpke', 'expressway' => 'expy', 'plaza' => 'plz',
        'north' => 'n', 'south' => 's', 'east' => 'e', 'west' => 'w',
        'northeast' => 'ne', 'northwest' => 'nw', 'southeast' => 'se', 'southwest' => 'sw',
    ];

    private const ORDINALS = [
        'first' => '1', 'second' => '2', 'third' => '3', 'fourth' => '4', 'fifth' => '5',
        'sixth' => '6', 'seventh' => '7', 'eighth' => '8', 'ninth' => '9', 'tenth' => '10',
    ];

    private const FILLER = ['please', 'pls', 'plz', 'thanks', 'kindly'];

    private const STATES = [
        'alabama' => 'AL', 'alaska' => 'AK', 'arizona' => 'AZ', 'arkansas' => 'AR', 'california' => 'CA', 'colorado' => 'CO',
        'connecticut' => 'CT', 'delaware' => 'DE', 'district of columbia' => 'DC', 'florida' => 'FL', 'georgia' => 'GA',
        'hawaii' => 'HI', 'idaho' => 'ID', 'illinois' => 'IL', 'indiana' => 'IN', 'iowa' => 'IA', 'kansas' => 'KS',
        'kentucky' => 'KY', 'louisiana' => 'LA', 'maine' => 'ME', 'maryland' => 'MD', 'massachusetts' => 'MA',
        'michigan' => 'MI', 'minnesota' => 'MN', 'mississippi' => 'MS', 'missouri' => 'MO', 'montana' => 'MT',
        'nebraska' => 'NE', 'nevada' => 'NV', 'new hampshire' => 'NH', 'new jersey' => 'NJ', 'new mexico' => 'NM',
        'new york' => 'NY', 'north carolina' => 'NC', 'north dakota' => 'ND', 'ohio' => 'OH', 'oklahoma' => 'OK',
        'oregon' => 'OR', 'pennsylvania' => 'PA', 'rhode island' => 'RI', 'south carolina' => 'SC', 'south dakota' => 'SD',
        'tennessee' => 'TN', 'texas' => 'TX', 'utah' => 'UT', 'vermont' => 'VT', 'virginia' => 'VA', 'washington' => 'WA',
        'west virginia' => 'WV', 'wisconsin' => 'WI', 'wyoming' => 'WY',
    ];

    /** Lower case, punctuation to spaces, single spaces. */
    public static function plain(?string $value): string
    {
        $value = mb_strtolower(trim((string) $value));
        $value = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value);

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    /** "Jamie Carter" = "carter, jamie" = "Mr. Jamie Carter". "Jamie Carter" ≠ "Jamie Carver". */
    public static function namesEqual(?string $a, ?string $b): bool
    {
        $tokens = static function (?string $v): array {
            $t = array_values(array_filter(explode(' ', self::plain($v)), static fn(string $w): bool => $w !== '' && !in_array($w, self::HONORIFICS, true)));
            sort($t);

            return $t;
        };

        return $tokens($a) === $tokens($b);
    }

    /** pickup / delivery / dine-in, however Order58 spells it ("take-out", "Pick up", "Delivery"). */
    public static function orderType(?string $value): string
    {
        $v = self::plain($value);

        return match (true) {
            str_contains($v, 'deliver') => 'delivery',
            str_contains($v, 'pick') || str_contains($v, 'take') || str_contains($v, 'carry') || str_contains($v, 'to go') => 'pickup',
            str_contains($v, 'dine') => 'dine-in',
            default => $v,
        };
    }

    /** cash / card, however it is spelled ("Credit Card", "card", "VISA"). */
    public static function paymentMethod(?string $value): string
    {
        $v = self::plain($value);

        return match (true) {
            str_contains($v, 'cash') => 'cash',
            preg_match('/\b(card|credit|debit|visa|master|amex|discover)\b/', $v) === 1 => 'card',
            default => $v,
        };
    }

    /** Free text (an instruction or an order note): case, punctuation, spacing and filler words forgiven. */
    public static function freeText(?string $value): string
    {
        $v = (string) preg_replace('/\bthank you\b/', ' ', self::plain($value));
        $words = array_filter(explode(' ', $v), static fn(string $w): bool => $w !== '' && !in_array($w, self::FILLER, true));

        return implode(' ', $words);
    }

    /** "61 Test Avenue" = "61 test ave." ; "61 Test Avenue" ≠ "16 Test Avenue". */
    public static function street(?string $value): string
    {
        $words = array_map(static fn(string $w): string => self::STREET_WORDS[$w] ?? $w, explode(' ', self::plain($value)));

        return trim(implode(' ', $words));
    }

    /**
     * A unit as one comparable string ("" when there is none): the apartment / unit / suite / room number, the
     * floor and the building, each normalised — see {@see unitParts()}. Used to decide whether a unit is present.
     */
    public static function unit(?string $value): string
    {
        $parts = array_filter(self::unitParts($value), static fn(?string $v): bool => $v !== null);
        ksort($parts);
        $out = [];

        foreach ($parts as $kind => $v) {
            $out[] = $kind . ' ' . $v;
        }

        return implode(' | ', $out);
    }

    /**
     * Two units are the same place.
     *
     * "Apt 2" = "#2" = "Unit 2" = "Suite 2" = "2" (the label is formatting; the number is the place);
     * "2nd Fl" = "2nd Floor" = "Floor 2" = "Fl. 2"; "Bldg 3" = "Building 3". A floor written beside an
     * apartment on one side only is a description of that apartment ("Apt 2" = "Apt 2, 3rd Fl"). Never equal:
     * different numbers ("Apt 2" ≠ "Apt 12"), an apartment and a floor ("Apt 2" ≠ "2nd Fl"), two different
     * floors, a building on one side only, or any other words that differ.
     */
    public static function unitsEqual(?string $a, ?string $b): bool
    {
        $pa = self::unitParts($a);
        $pb = self::unitParts($b);

        foreach (['unit', 'building', 'other'] as $kind) {
            if ($pa[$kind] !== $pb[$kind]) {
                return false;
            }
        }

        if ($pa['floor'] === $pb['floor']) {
            return true;
        }

        // A floor on one side only is forgiven only beside an apartment both sides agree on (checked above).
        return ($pa['floor'] === null || $pb['floor'] === null) && $pa['unit'] !== null;
    }

    /**
     * The parts of a unit line.
     *
     * @return array{unit: ?string, floor: ?string, building: ?string, other: ?string}
     */
    public static function unitParts(?string $value): array
    {
        $v = ' ' . mb_strtolower(trim((string) $value)) . ' ';
        $v = str_replace('#', ' # ', $v);

        // "second floor" → "2 floor".
        foreach (self::ORDINALS as $word => $number) {
            $v = (string) preg_replace('/\b' . $word . '\b(?=\s+(?:fl|flr|floor)\b)/', $number, $v);
        }

        // A designator is a number, optionally with letters ("2B", "12-3"), or one letter ("Apt B") — so "no
        // stairs" or "Unit Rd" are never read as units.
        $designator = '(\d+[a-z]?(?:-[a-z0-9]+)?|[a-z]\d*(?:-[a-z0-9]+)?)\b';
        $patterns = [
            ['/\b(\d+)\s*(?:st|nd|rd|th)?\s*(?:fl|flr|floor)\b\.?/', 'floor'],
            ['/\b(?:fl|flr|floor)\b\.?\s*#?\s*(\d+)\b/', 'floor'],
            ['/\b(?:bldg|building)\b\.?\s*#?\s*' . $designator . '/', 'building'],
            ['/\b(?:apt|apartment|unit|suite|ste|room|rm|no|number)\b\.?\s*#?\s*' . $designator . '/', 'unit'],
            ['/#\s*' . $designator . '/', 'unit'],
        ];
        /** @var array{unit: list<string>, floor: list<string>, building: list<string>} $found */
        $found = ['unit' => [], 'floor' => [], 'building' => []];

        foreach ($patterns as [$pattern, $kind]) {
            if (preg_match_all($pattern, $v, $matches) > 0) {
                foreach ($matches[1] as $match) {
                    $found[$kind][] = self::designator($match);
                }

                $v = (string) preg_replace($pattern, ' ', $v);
            }
        }

        $rest = self::plain($v);
        $other = null;

        if ($rest !== '') {
            if (preg_match('/^[a-z]?\d+[a-z]?(?: \d+)?$|^[a-z]$/', $rest) === 1) {
                $found['unit'][] = self::designator($rest);
            } else {
                $other = $rest;
            }
        }

        return [
            'unit' => self::joined($found['unit']),
            'floor' => self::joined($found['floor']),
            'building' => self::joined($found['building']),
            'other' => $other,
        ];
    }

    /** @param list<string> $values */
    private static function joined(array $values): ?string
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values === [] ? null : implode(' ', $values);
    }

    /** "02" = "2", "2-B" = "2b" = "2 B". */
    private static function designator(string $value): string
    {
        $d = (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($value));
        $d = ltrim($d, '0');

        return $d === '' ? '0' : $d;
    }

    /** "New York" = "NY" = "ny". */
    public static function state(?string $value): string
    {
        $v = self::plain($value);

        return self::STATES[$v] ?? strtoupper($v);
    }

    /** The five-digit ZIP: "11520-1234" = "11520". */
    public static function zip(?string $value): string
    {
        $digits = (string) preg_replace('/\D+/', '', (string) $value);

        return strlen($digits) >= 5 ? substr($digits, 0, 5) : $digits;
    }

    public static function city(?string $value): string
    {
        return self::plain($value);
    }
}
