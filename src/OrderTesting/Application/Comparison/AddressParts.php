<?php

declare(strict_types=1);

namespace App\OrderTesting\Application\Comparison;

use App\OrderTesting\Domain\Comparison\NormalizedAddress;

use function array_map;
use function array_unshift;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function preg_match;
use function preg_replace;
use function str_contains;
use function strtoupper;
use function trim;

/**
 * Version 2: one delivery address as the five parts it is scored on — street (house number and street),
 * unit, city, state and ZIP — from the structured fields when the order has them, otherwise read from the
 * one-line address Order58 stores ("61 Test Avenue, Freeport, NY 11520, USA"). The street line itself is
 * redacted from stored orders, so the one-line address is usually where the street is found.
 */
final readonly class AddressParts
{
    private function __construct(
        public ?string $street,
        public ?string $unit,
        public ?string $city,
        public ?string $state,
        public ?string $zip,
    ) {}

    public static function of(NormalizedAddress $address): self
    {
        $street = self::clean($address->street);
        $units = [];
        $city = self::clean($address->city);
        $state = self::clean($address->state);
        $zip = self::clean($address->postalCode);

        if (($second = self::clean($address->street2)) !== null) {
            $units[] = $second;
        }

        // A street field holding the whole formatted line ("100 Example Ave, Testville, NY 10001, USA" —
        // what an address picker writes into it) is read like the one-line address: its first part is the
        // street, the rest only fills what the structured fields left empty.
        if ($street !== null && str_contains($street, ',')) {
            $line = self::fromLine($street);
            $street = $line['street'];
            $units = [...$units, ...$line['units']];
            $city ??= $line['city'];
            $state ??= $line['state'];
            $zip ??= $line['zip'];
        } elseif ($street !== null) {
            [$street, $found] = self::splitUnits($street);
            $units = [...$units, ...$found];
        }

        $destination = self::clean($address->destination);

        if ($destination !== null) {
            $line = self::fromLine($destination);
            $street ??= $line['street'];
            $city ??= $line['city'];
            $state ??= $line['state'];
            $zip ??= $line['zip'];

            // The one-line address's unit counts only when no other field gave one (it repeats them).
            if ($units === []) {
                $units = $line['units'];
            }
        }

        return new self($street, self::joinUnits($units), $city, $state === null ? null : strtoupper($state), $zip);
    }

    /**
     * "61 Test Avenue, Apt 2, Freeport, NY 11520, USA" → street, units, city, state, ZIP (a trailing country
     * dropped; a part that is only a unit — "Apt 2", "2nd Fl", "#5" — is a unit, never the city).
     *
     * @return array{street: ?string, units: list<string>, city: ?string, state: ?string, zip: ?string}
     */
    private static function fromLine(string $line): array
    {
        $parts = array_map('trim', explode(',', $line));

        if (count($parts) > 1 && preg_match('/^(usa|us|united states( of america)?)$/i', $parts[count($parts) - 1]) === 1) {
            unset($parts[count($parts) - 1]);
        }

        $parts = array_values($parts);
        [$street, $units] = self::splitUnits($parts[0] ?? '');
        $rest = [];

        foreach (array_slice($parts, 1) as $part) {
            if (self::isUnitOnly($part)) {
                $units[] = $part;
            } else {
                $rest[] = $part;
            }
        }

        $out = ['street' => self::clean($street), 'units' => $units, 'city' => null, 'state' => null, 'zip' => null];

        if (count($rest) >= 2) {
            $out['city'] = self::clean($rest[0]);

            // "NY 11520", or "NY" with the ZIP in the next part.
            if (preg_match('/^([A-Za-z .]+?)\s*(\d{5}(?:-\d{4})?)?$/', $rest[1], $m) === 1) {
                $out['state'] = self::clean($m[1]);
                $out['zip'] = self::clean($m[2] ?? null);
            }

            $out['zip'] ??= self::clean($rest[2] ?? null);
        } elseif (count($rest) === 1) {
            $out['city'] = self::clean($rest[0]);
        }

        return $out;
    }

    /**
     * Unit designators written at the end of a street line come off it: "101 S Bergen Pl 2nd Fl" → street
     * "101 S Bergen Pl", unit "2nd Fl"; "61 Test Ave Apt 2B" → "Apt 2B"; "61 Test Ave #4" → "#4". A street
     * name is never cut: "100 2nd Ave", "12 Floral Ave" and "1 Unit Rd" stay whole (a unit needs its
     * label AND a number or a single letter, at the very end).
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function splitUnits(string $street): array
    {
        $designator = '(?:\d+[a-z]?(?:-[a-z0-9]+)?|[a-z]\d*(?:-[a-z0-9]+)?)';
        $patterns = [
            '/^(.*?)[\s,]+((?:apt|apartment|unit|suite|ste|room|rm|bldg|building)\.?\s*#?\s*' . $designator . ')$/i',
            '/^(.*?)[\s,]*(#\s*' . $designator . ')$/i',
            '/^(.*?)[\s,]+(\d+\s*(?:st|nd|rd|th)?\s*(?:fl|flr|floor)\.?)$/i',
            '/^(.*?)[\s,]+((?:fl|flr|floor)\.?\s*#?\s*\d+)$/i',
            '/^(.*?)[\s,]+((?:first|second|third|fourth|fifth|sixth|seventh|eighth|ninth|tenth)\s+(?:fl|flr|floor)\.?)$/i',
        ];
        $units = [];
        $street = trim($street);

        for ($i = 0; $i < 4; $i++) {
            $cut = false;

            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $street, $m) === 1 && trim($m[1]) !== '') {
                    array_unshift($units, trim($m[2]));
                    $street = trim($m[1], " \t,");
                    $cut = true;

                    break;
                }
            }

            if (!$cut) {
                break;
            }
        }

        return [$street, $units];
    }

    /** A comma part that is a unit and nothing else ("Apt 2", "Suite 200", "2nd Fl", "#5") — never a bare number. */
    private static function isUnitOnly(string $part): bool
    {
        return preg_match('/\b(?:apt|apartment|unit|suite|ste|room|rm|bldg|building|fl|flr|floor)\b|#/i', $part) === 1
            && EquivalenceRules::unit($part) !== ''
            && EquivalenceRules::unitParts($part)['other'] === null;
    }

    /** @param list<string> $units */
    private static function joinUnits(array $units): ?string
    {
        $seen = [];
        $out = [];

        foreach ($units as $unit) {
            $key = EquivalenceRules::unit($unit);

            if ($key !== '' && !isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $unit;
            }
        }

        return $out === [] ? null : implode(', ', $out);
    }

    private static function clean(?string $value): ?string
    {
        $value = trim((string) preg_replace('/\s+/', ' ', (string) $value));

        return $value === '' ? null : $value;
    }
}
