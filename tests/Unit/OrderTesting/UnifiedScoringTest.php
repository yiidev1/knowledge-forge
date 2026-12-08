<?php

declare(strict_types=1);

namespace App\Tests\Unit\OrderTesting;

use App\OrderTesting\Application\Comparison\ComparisonScorer;
use App\OrderTesting\Application\Comparison\EquivalenceRules;
use App\OrderTesting\Application\Comparison\ItemConsolidator;
use App\OrderTesting\Application\Comparison\OrderComparator;
use App\OrderTesting\Application\Comparison\OrderNormalizer;
use App\OrderTesting\Application\Comparison\ScoringPolicies;
use App\OrderTesting\Application\Comparison\ScoringPolicy;
use App\OrderTesting\Domain\Comparison\ComparisonScore;
use App\OrderTesting\Domain\Comparison\ItemAvailability;
use App\OrderTesting\Domain\Comparison\NormalizedAddress;
use App\OrderTesting\Domain\Comparison\NormalizedCustomer;
use App\OrderTesting\Domain\Comparison\NormalizedItem;
use App\OrderTesting\Domain\Comparison\NormalizedOrder;
use App\OrderTesting\Domain\Comparison\NormalizedTotals;
use App\OrderTesting\Domain\Comparison\OriginalItems;
use App\Shared\Order58\Items\CanonicalItem;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_key_exists;
use function array_merge;
use function array_values;
use function dirname;
use function file_get_contents;
use function implode;
use function is_string;
use function json_decode;
use function round;
use function sort;
use function strtolower;

/**
 * The unified scoring (version 2) — ONE policy for Manage Orders, Practice Orders and AI Order Training.
 *
 * Every case runs the real comparator and the real scorer on synthetic orders, and asserts the exact
 * percentage. Each expected number is derived by hand in the case's comment, from these weights:
 *
 *   Sections        Customer 15 · Order 20 · Delivery address 15 · Order items 50
 *   Order fields    Order type 45 · Payment method 45 · Order note 10
 *   Address fields  Street 50 · Unit 10 · City 15 · State 10 · ZIP 15
 *   Customer        Customer name 100 (phone, e-mail, count are never scored)
 *   Item facets     Product 20 · Quantity 40 · Size/combination 15 · Extras 15 · Instructions 10
 *
 * A section (or field, or facet) that does not apply leaves the denominator; the rest share its weight
 * in proportion. Items: every line on either side is one unit, a missing or extra line earns 0.
 *
 * The base original is a delivery for Jamie Carter, paid cash, with an order note and three lines:
 * Egg Roll ×2 · Pizza ×1 (Large, Extra cheese, "Well done") · Soda ×3. The base submitted order is an
 * exact copy, so each case changes only what it is about.
 */
final class UnifiedScoringTest extends TestCase
{
    /* ---- 1. Fully correct --------------------------------------------------------------------------- */

    public function testACompletelyCorrectOrderScoresOneHundred(): void
    {
        $score = $this->v2(self::order(), self::order());

        self::assertSame(100.0, self::pct($score));
        self::assertSame(ScoringPolicy::V2, $score->version);
        self::assertSame([], $score->criticalErrors);
        self::assertSame(
            [ComparisonScorer::CUSTOMER => [100.0, 15.0], ComparisonScorer::ORDER => [100.0, 20.0], ComparisonScorer::ADDRESS => [100.0, 15.0], ComparisonScorer::ITEMS => [100.0, 50.0]],
            self::sections($score),
        );
    }

    /* ---- 2. Customer name --------------------------------------------------------------------------- */

    /** Customer details = name only → 0% of the 15 → 85.00. */
    public function testAWrongCustomerNameCostsTheCustomerShare(): void
    {
        $score = $this->v2(self::order(), self::order(['last' => 'Carver']));

        self::assertSame(85.0, self::pct($score));
        self::assertSame(0.0, $score->section(ComparisonScorer::CUSTOMER)?->percent);
    }

    /** The original holds a name, the submitted order none: missing = wrong → 85.00. */
    public function testACustomerNameMissingFromTheSubmittedOrderCountsAsWrong(): void
    {
        $score = $this->v2(self::order(), self::order(['first' => null, 'last' => null]));

        self::assertSame(85.0, self::pct($score));
        self::assertSame(1, $score->section(ComparisonScorer::CUSTOMER)?->missing);
    }

    /**
     * The original has no customer name: Customer details does not apply. Shares become
     * Order 20/85 = 23.53, Address 15/85 = 17.65, Items 50/85 = 58.82. A name typed anyway is not charged.
     */
    public function testCustomerDetailsMissingFromTheOriginalAreNotApplicable(): void
    {
        $original = self::order(['first' => null, 'last' => null]);
        $score = $this->v2($original, self::order(['first' => 'Someone', 'last' => 'Else']));

        self::assertSame(100.0, self::pct($score));
        self::assertNull($score->section(ComparisonScorer::CUSTOMER)?->percent);
        self::assertSame(
            [ComparisonScorer::CUSTOMER => [null, 0.0], ComparisonScorer::ORDER => [100.0, 23.53], ComparisonScorer::ADDRESS => [100.0, 17.65], ComparisonScorer::ITEMS => [100.0, 58.82]],
            self::sections($score),
        );

        // Wrong order type on top: Order 55% → (55×20 + 100×15 + 100×50) / 85 = 7600/85 = 89.41.
        self::assertSame(89.41, self::pct($this->v2($original, self::order(['type' => 'pickup']))));
    }

    /** Word order, case, punctuation and an honorific are formatting, not a different name. */
    public function testEquivalentNameWritingIsAccepted(): void
    {
        self::assertSame(100.0, self::pct($this->v2(self::order(), self::order(['first' => 'CARTER,', 'last' => 'jamie']))));
        self::assertSame(100.0, self::pct($this->v2(self::order(), self::order(['first' => 'Mr. Jamie', 'last' => 'Carter']))));
        self::assertFalse(EquivalenceRules::namesEqual('Jamie Carter', 'Jamie Carver'));
    }

    /* ---- 3. Phone (filled in automatically) --------------------------------------------------------- */

    public function testThePhoneIsNeverScored(): void
    {
        self::assertSame(100.0, self::pct($this->v2(self::order(), self::order(['phone' => '5165559999']))));
        self::assertSame(100.0, self::pct($this->v2(self::order(), self::order(['phone' => null]))));
        self::assertSame(100.0, self::pct($this->v2(self::order(['phone' => null]), self::order())));
    }

    /* ---- 4. Order type and payment method ----------------------------------------------------------- */

    /**
     * Order details: type 45 lost of 100 → 55% of 20 = 11 → 91.00. The address still counts: whether it
     * applies is decided from the original (a delivery), never from what was typed.
     */
    public function testAWrongOrderType(): void
    {
        $score = $this->v2(self::order(), self::order(['type' => 'pickup']));

        self::assertSame(91.0, self::pct($score));
        self::assertSame(55.0, self::r($score->section(ComparisonScorer::ORDER)?->percent));
        self::assertSame(15.0, self::r($score->section(ComparisonScorer::ADDRESS)?->weight));
        self::assertContains('Wrong order type (pickup / delivery).', $score->criticalErrors);
    }

    /** Payment 45 lost → 91.00; both wrong → Order 10% → 82.00. */
    public function testAWrongPaymentMethod(): void
    {
        $score = $this->v2(self::order(), self::order(['payment' => 'card']));

        self::assertSame(91.0, self::pct($score));
        self::assertContains('Wrong payment method.', $score->criticalErrors);
        self::assertSame(82.0, self::pct($this->v2(self::order(), self::order(['type' => 'pickup', 'payment' => 'card']))));
    }

    /** "Delivery" = "delivery", "take-out" = "pickup", "Credit Card" = "card", "CASH" = "cash". */
    public function testEquivalentOrderTypeAndPaymentWritingIsAccepted(): void
    {
        self::assertSame(100.0, self::pct($this->v2(self::order(), self::order(['type' => 'Delivery', 'payment' => 'CASH']))));

        $pickupCard = ['type' => 'pickup', 'payment' => 'card'] + self::NO_ADDRESS;
        self::assertSame(100.0, self::pct($this->v2(self::order($pickupCard), self::order(['type' => 'Take-out', 'payment' => 'Credit Card'] + self::NO_ADDRESS))));
    }

    /* ---- 5. Delivery address ------------------------------------------------------------------------ */

    /** Street 50 lost of 100 → Address 50% → 7.5 of 15 lost → 92.50. */
    public function testAWrongStreet(): void
    {
        $score = $this->v2(self::order(), self::order(['street' => '16 Test Avenue']));

        self::assertSame(92.5, self::pct($score));
        self::assertContains('Wrong or missing delivery address.', $score->criticalErrors);
    }

    /** ZIP 15 lost → 85% → 2.25 lost → 97.75 (flagged); a wrong city costs the same but is not flagged. */
    public function testAWrongZipOrCity(): void
    {
        $zip = $this->v2(self::order(), self::order(['zip' => '11530']));
        self::assertSame(97.75, self::pct($zip));
        self::assertContains('Wrong or missing delivery address.', $zip->criticalErrors);

        $city = $this->v2(self::order(), self::order(['city' => 'Baldwin']));
        self::assertSame(97.75, self::pct($city));
        self::assertSame([], $city->criticalErrors);
    }

    /** "Ave." = "Avenue", "#2" = "Apt 2", "New York" = "NY", ZIP+4 = ZIP, case. */
    public function testEquivalentAddressWritingIsAccepted(): void
    {
        $demo = self::order(['street' => '61 test ave.', 'unit' => '#2', 'city' => 'FREEPORT', 'state' => 'New York', 'zip' => '11520-1234']);

        self::assertSame(100.0, self::pct($this->v2(self::order(), $demo)));
    }

    /**
     * The mirror keeps no street column (it is redacted), only the formatted destination line — which is
     * parsed into street / city / state / ZIP. No unit on either side: fields share 90.
     * A wrong street: 50/90 of the 15 lost = 8.33 → 91.67.
     */
    public function testAnAddressGivenOnlyAsADestinationLineIsParsed(): void
    {
        $original = self::order(self::destinationOnly('61 Test Avenue, Freeport, NY 11520, USA'));

        self::assertSame(100.0, self::pct($this->v2($original, self::order(self::destinationOnly('61 Test Ave, Freeport, New York 11520')))));
        self::assertSame(91.67, self::pct($this->v2($original, self::order(self::destinationOnly('16 Test Ave, Freeport, NY 11520, USA')))));
    }

    /** An address picker writes the whole line into the street field; it is read like the one-line address. */
    public function testAStreetFieldHoldingTheWholeLineIsParsed(): void
    {
        $original = self::order(self::destinationOnly('61 Test Avenue, Freeport, NY 11520, USA'));
        $demo = self::order(['street' => '61 Test Ave, Freeport, NY 11520, USA'] + self::destinationOnly('61 Test Ave, Freeport, NY 11520, USA'));

        self::assertSame(100.0, self::pct($this->v2($original, $demo)));
        self::assertSame(91.67, self::pct($this->v2($original, self::order(['street' => '16 Test Ave, Freeport, NY 11520, USA'] + self::NO_ADDRESS))));
    }

    /**
     * The reported pair (#15275271 against demo #16635331, personal data synthetic), version 2.
     *
     * No customer name in the original → Customer N/A; shares Order 20/85, Address 15/85, Items 50/85.
     * Order: type + payment match (no note) → 100. Address: the demo's street field holds the whole line,
     * the original's street is redacted and read from its destination — same street, city, state, ZIP → 100.
     * Items, 7 units: Wings — additions differ: Product 20 + Qty 40 + Size 15 earned of 90 in play = 0.8333;
     * Shrimp w. Lobster Sauce, Ice Tea, Shrimp Egg Roll, Crispy Noodle — only the unit price differs (not
     * scored) = 1 each; Egg Foo Young Sauce missing = 0; Clear Soup extra = 0 → 4.8333/7 = 69.05%.
     * Overall (100×20 + 100×15 + 69.05×50)/85 = 81.79.
     */
    public function testTheReportedRegressionPair(): void
    {
        $json = (string) file_get_contents(dirname(__DIR__, 2) . '/_data/order-testing/regression/15275271-16635331.json');
        $fixture = json_decode($json, true);
        self::assertIsArray($fixture);
        $demo = $fixture['demo'];
        self::assertIsArray($demo);
        $demo['data']['shipping']['street1'] = $fixture['demoStreet'];
        $items = [];

        foreach ($fixture['originalItems'] as $item) {
            self::assertIsArray($item);
            $items[] = NormalizedItem::fromCanonical(CanonicalItem::fromArray($item));
        }

        $comparison = (new OrderComparator())->compare(
            (new OrderNormalizer())->normalize($fixture['original']),
            (new OrderNormalizer())->normalize($demo),
            OriginalItems::of(ItemAvailability::Synced, $items),
            ScoringPolicy::v2(),
        );
        $score = (new ComparisonScorer())->score($comparison, ScoringPolicy::v2());

        self::assertSame(81.79, self::pct($score));
        self::assertSame(
            [ComparisonScorer::CUSTOMER => [null, 0.0], ComparisonScorer::ORDER => [100.0, 23.53], ComparisonScorer::ADDRESS => [100.0, 17.65], ComparisonScorer::ITEMS => [69.05, 58.82]],
            self::sections($score),
        );
        self::assertSame(['A product is missing.', 'A product was added that was not ordered.'], $score->criticalErrors);
    }

    /* ---- 6. Pickup: the address share is redistributed --------------------------------------------- */

    /** Pickup: Customer 15/85 = 17.65, Order 20/85 = 23.53, Items 50/85 = 58.82. */
    public function testAPickupOrderGivesTheAddressShareToTheOthers(): void
    {
        $original = self::order(['type' => 'pickup'] + self::NO_ADDRESS);
        $score = $this->v2($original, self::order(['type' => 'pickup'] + self::NO_ADDRESS));

        self::assertSame(100.0, self::pct($score));
        self::assertSame(
            [ComparisonScorer::CUSTOMER => [100.0, 17.65], ComparisonScorer::ORDER => [100.0, 23.53], ComparisonScorer::ADDRESS => [null, 0.0], ComparisonScorer::ITEMS => [100.0, 58.82]],
            self::sections($score),
        );
    }

    /**
     * Pickup with Egg Roll ×3 instead of ×2: that line earns Product 20 of 60 in play = 1/3; items
     * (1/3 + 1 + 1)/3 = 77.78%; overall (77.78×50 + 100×35)/85 = 86.93.
     */
    public function testAPickupOrderWithAWrongQuantity(): void
    {
        $original = self::order(['type' => 'pickup'] + self::NO_ADDRESS);
        $demo = self::order(['type' => 'pickup', 'items' => self::items(['Egg Roll' => ['qty' => '3']])] + self::NO_ADDRESS);

        self::assertSame(86.93, self::pct($this->v2($original, $demo)));
    }

    /**
     * Typing "delivery" and an address for a pickup original does not switch the address on: it stays
     * not applicable, and the order type is wrong → (100×15 + 55×20 + 100×50)/85 = 89.41.
     */
    public function testTheSubmittedOrderTypeCannotSwitchTheAddressOn(): void
    {
        $original = self::order(['type' => 'pickup'] + self::NO_ADDRESS);
        $score = $this->v2($original, self::order());

        self::assertSame(89.41, self::pct($score));
        self::assertNull($score->section(ComparisonScorer::ADDRESS)?->percent);
        self::assertNotContains('Wrong or missing delivery address.', $score->criticalErrors);
    }

    /* ---- 7. Wrong product = missing + extra --------------------------------------------------------- */

    /** Spring Roll instead of Egg Roll: 4 units (Egg Roll 0, Pizza 1, Soda 1, Spring Roll 0) → 50% → 75.00. */
    public function testAWrongProductIsAMissingLinePlusAnExtraLine(): void
    {
        $items = self::items();
        $items[0] = self::item('Spring Roll', 201, '2');
        $score = $this->v2(self::order(), self::order(['items' => $items]));

        self::assertSame(75.0, self::pct($score));
        $section = $score->section(ComparisonScorer::ITEMS);
        self::assertSame([1, 1, 4], [$section?->missing, $section?->extra, $section?->scoredUnits]);
        self::assertContains('A product is missing.', $score->criticalErrors);
        self::assertContains('A product was added that was not ordered.', $score->criticalErrors);
    }

    /* ---- 8. Quantity ------------------------------------------------------------------------------- */

    /** Egg Roll ×3, ×1 or no quantity: that line = 20/60 → items 77.78% → 50 + 38.89 = 88.89. */
    public function testAWrongOrMissingQuantity(): void
    {
        foreach (['3', '1', null] as $qty) {
            $demo = self::order(['items' => self::items(['Egg Roll' => ['qty' => $qty]])]);

            self::assertSame(88.89, self::pct($this->v2(self::order(), $demo)), 'qty ' . ($qty ?? 'none'));
        }
    }

    /* ---- 9. Size / combination --------------------------------------------------------------------- */

    /** Pizza "Small" instead of "Large" (or no size): line 85/100 → items 95% → 97.50. */
    public function testAWrongOrMissingSize(): void
    {
        self::assertSame(97.5, self::pct($this->v2(self::order(), self::order(['items' => self::items(['Pizza' => ['combos' => ['Small']]])]))));
        self::assertSame(97.5, self::pct($this->v2(self::order(), self::order(['items' => self::items(['Pizza' => ['combos' => []]])]))));
    }

    /** A size on Egg Roll, whose original has none, is charged: 60 of 75 in play = 0.8 → items 93.33% → 96.67. */
    public function testASizeTheOriginalDoesNotHaveIsCharged(): void
    {
        $score = $this->v2(self::order(), self::order(['items' => self::items(['Egg Roll' => ['combos' => ['Large']]])]));

        self::assertSame(96.67, self::pct($score));
    }

    /* ---- 10. Extras / add-ons ---------------------------------------------------------------------- */

    /** Pizza "Extra onions" instead of "Extra cheese" (or no extra): 85/100 → 97.50. */
    public function testWrongOrMissingExtras(): void
    {
        self::assertSame(97.5, self::pct($this->v2(self::order(), self::order(['items' => self::items(['Pizza' => ['adds' => ['Extra onions']]])]))));
        self::assertSame(97.5, self::pct($this->v2(self::order(), self::order(['items' => self::items(['Pizza' => ['adds' => []]])]))));
    }

    /** An extra on a line whose original has none: 60 of 75 → 96.67 (never ignored). */
    public function testAnExtraTheOriginalDoesNotHaveIsCharged(): void
    {
        self::assertSame(96.67, self::pct($this->v2(self::order(), self::order(['items' => self::items(['Egg Roll' => ['adds' => ['Extra sauce']]])]))));
    }

    /* ---- 11. Item instructions --------------------------------------------------------------------- */

    /**
     * "well done, please!" = "Well done". A different instruction or none: 90/100 → items 96.67% → 98.33.
     * An instruction on Egg Roll, whose original has none: 60 of 70 → items 95.24% → 97.62.
     */
    public function testItemInstructions(): void
    {
        self::assertSame(100.0, self::pct($this->v2(self::order(), self::order(['items' => self::items(['Pizza' => ['instr' => 'well done, please!']])]))));
        self::assertSame(98.33, self::pct($this->v2(self::order(), self::order(['items' => self::items(['Pizza' => ['instr' => 'Light bake']])]))));
        self::assertSame(98.33, self::pct($this->v2(self::order(), self::order(['items' => self::items(['Pizza' => ['instr' => null]])]))));
        self::assertSame(97.62, self::pct($this->v2(self::order(), self::order(['items' => self::items(['Egg Roll' => ['instr' => 'Extra crispy']])]))));
    }

    /* ---- 12. Missing and extra items --------------------------------------------------------------- */

    /** Soda missing: (1 + 1 + 0)/3 = 66.67% → 83.33. Soda and Egg Roll missing: 33.33% → 66.67. */
    public function testMissingItems(): void
    {
        $one = $this->v2(self::order(), self::order(['items' => self::items(['Soda' => null])]));
        self::assertSame(83.33, self::pct($one));
        self::assertContains('A product is missing.', $one->criticalErrors);

        $two = $this->v2(self::order(), self::order(['items' => self::items(['Soda' => null, 'Egg Roll' => null])]));
        self::assertSame(66.67, self::pct($two));
        self::assertContains('2 products are missing.', $two->criticalErrors);
    }

    /** One extra line: 3 of 4 units → 75% → 87.50. Two: 3 of 5 → 60% → 80.00. */
    public function testExtraItemsEarnNothingAndAddToTheDenominator(): void
    {
        $one = $this->v2(self::order(), self::order(['items' => [...self::items(), self::item('Fries', 104, '1')]]));
        self::assertSame(87.5, self::pct($one));
        self::assertContains('A product was added that was not ordered.', $one->criticalErrors);

        $two = $this->v2(self::order(), self::order(['items' => [...self::items(), self::item('Fries', 104, '1'), self::item('Wings', 105, '1')]]));
        self::assertSame(80.0, self::pct($two));
        self::assertContains('2 products were added that were not ordered.', $two->criticalErrors);
    }

    /**
     * Adding anything unexpected lowers the score, whatever the starting point: an extra product, an extra
     * size / add-on / instruction on a line, an order note or an apartment / unit the original does not hold.
     *
     * @dataProvider startingPoints
     *
     * @param array<string, mixed> $base
     */
    public function testAddingSomethingUnexpectedNeverRaisesTheScore(array $base): void
    {
        // Neither order has a note or a unit to begin with, so adding one is the only change.
        $original = self::order(['note' => null, 'unit' => null]);
        $base = array_merge(['note' => null, 'unit' => null], $base);
        $before = self::pct($this->v2($original, self::order($base)));
        $items = $base['items'] ?? self::items();

        $additions = [
            'extra product' => ['items' => [...$items, self::item('Fries', 104, '1')]],
            'extra size' => ['items' => self::with($items, 'Soda', ['combos' => ['Large']])],
            'extra add-on' => ['items' => self::with($items, 'Soda', ['adds' => ['Ice']])],
            'extra instruction' => ['items' => self::with($items, 'Soda', ['instr' => 'No ice'])],
            'order note' => ['note' => 'Call on arrival'],
            'unit' => ['unit' => 'Apt 9'],
        ];

        foreach ($additions as $what => $change) {
            $after = self::pct($this->v2($original, self::order(array_merge($base, $change))));

            // Every one of these changes what is made or delivered, so each LOWERS the score (never only "no gain").
            self::assertLessThan($before, $after, $what);
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function startingPoints(): iterable
    {
        yield 'perfect' => [[]];
        yield 'wrong quantity' => [['items' => self::items(['Egg Roll' => ['qty' => '5']])]];
        yield 'missing product' => [['items' => self::items(['Pizza' => null])]];
        yield 'wrong name and type' => [['last' => 'Carver', 'type' => 'pickup']];
    }

    /* ---- 13. Identical lines combined; different options separate --------------------------------- */

    /** Egg Roll ×1 twice = Egg Roll ×2 → 100, on either side. Three times = ×3 → 88.89. */
    public function testIdenticalLinesAreCombinedFirst(): void
    {
        $split = [self::item('Egg Roll', 101, '1'), self::item('Egg Roll', 101, '1'), ...self::items(['Egg Roll' => null])];

        self::assertSame(100.0, self::pct($this->v2(self::order(), self::order(['items' => $split]))));
        self::assertSame(100.0, self::pct($this->v2(self::order(['items' => $split]), self::order())));

        $three = [self::item('Egg Roll', 101, '1'), ...$split];
        self::assertSame(88.89, self::pct($this->v2(self::order(), self::order(['items' => $three]))));
    }

    /**
     * Pizza Large ×1 + Pizza Small ×1 are two lines. Entering Pizza Large ×2 pairs Large with Large
     * (Product 20 + Size 15 earned, Quantity 40 lost → 35/75) and leaves Small missing (0):
     * items (0.4667 + 0)/2 = 23.33% → 50 + 11.67 = 61.67.
     */
    public function testTheSameProductWithDifferentOptionsStaysSeparate(): void
    {
        $original = self::order(['items' => [self::item('Pizza', 102, '1', ['Large']), self::item('Pizza', 102, '1', ['Small'])]]);

        self::assertSame(100.0, self::pct($this->v2($original, self::order(['items' => [self::item('Pizza', 102, '1', ['Small']), self::item('Pizza', 102, '1', ['Large'])]]))));

        $score = $this->v2($original, self::order(['items' => [self::item('Pizza', 102, '2', ['Large'])]]));
        self::assertSame(61.67, self::pct($score));
        self::assertSame(1, $score->section(ComparisonScorer::ITEMS)?->missing);
    }

    /* ---- 14. Blank, non-applicable and automatic fields -------------------------------------------- */

    /**
     * No order note in the original and none typed: type and payment share Order details (45/90 each), so a
     * wrong type costs half of it → 90.00 (91.00 when a note is in play). A note in the original left blank:
     * 10 of 100 lost → 98.00. "ring the bell, please" = "Ring the bell".
     */
    public function testBlankAndNotApplicableFields(): void
    {
        $noNote = self::order(['note' => null]);

        self::assertSame(100.0, self::pct($this->v2($noNote, self::order(['note' => null]))));
        self::assertSame(90.0, self::pct($this->v2($noNote, self::order(['note' => null, 'type' => 'pickup']))));
        self::assertSame(98.0, self::pct($this->v2(self::order(), self::order(['note' => null]))));
        self::assertSame(100.0, self::pct($this->v2(self::order(), self::order(['note' => 'ring the bell, please']))));
    }

    /* ---- 14b. Unexpected information that changes the order or the delivery ------------------------ */

    /**
     * An order note the original does not have tells the kitchen or the driver something the customer never
     * asked for: counted as wrong. Order details: type 45 + payment 45 + note 10 in play, note lost → 90%
     * → 2 of 20 lost → 98.00. A "note" that is only "Thank you!" says nothing and is not counted.
     */
    public function testAnUnexpectedOrderNoteCountsAsWrong(): void
    {
        $noNote = self::order(['note' => null]);
        $score = $this->v2($noNote, self::order(['note' => 'Leave at the door']));

        self::assertSame(98.0, self::pct($score));
        self::assertSame(90.0, self::r($score->section(ComparisonScorer::ORDER)?->percent));
        self::assertSame(100.0, self::pct($this->v2($noNote, self::order(['note' => 'Thank you!']))));
    }

    /**
     * An apartment / unit the original delivery does not have sends the driver to a door the customer never
     * gave: counted as wrong. Address: Street 50 + Unit 10 + City 15 + State 10 + ZIP 15 in play, unit lost →
     * 90% → 1.5 of 15 lost → 98.50 — typed in the unit field or inside the street line.
     */
    public function testAnUnexpectedUnitOnADeliveryCountsAsWrong(): void
    {
        $original = self::order(['unit' => null]);

        self::assertSame(98.5, self::pct($this->v2($original, self::order(['unit' => 'Apt 5']))));
        self::assertSame(98.5, self::pct($this->v2($original, self::order(['unit' => null, 'street' => '61 Test Avenue Apt 5']))));
        self::assertSame(98.5, self::pct($this->v2($original, self::order(['unit' => '3rd Floor']))));
    }

    /** Genuinely not applicable: a pickup has no delivery address, so a unit typed for it is never counted. */
    public function testAnUnexpectedUnitOnAPickupIsNotApplicable(): void
    {
        $original = self::order(['type' => 'pickup'] + self::NO_ADDRESS);
        $demo = self::order(['type' => 'pickup', 'street' => '61 Test Avenue', 'unit' => 'Apt 5', 'city' => 'Freeport']);

        self::assertSame(100.0, self::pct($this->v2($original, $demo)));
        self::assertNull($this->v2($original, $demo)->section(ComparisonScorer::ADDRESS)?->percent);
    }

    /**
     * Apartment, unit, suite and floor formats. Equal: "Apt 2" = "#2" = "Unit 2"; "2nd Fl" = "Floor 2" =
     * "second floor". Different (unit 10 of the address lost → 98.50): "Apt 2" ≠ "Apt 12", "Apt 2" ≠ "2nd Fl",
     * "2nd Fl" ≠ "3rd Fl".
     */
    public function testUnitAndFloorFormats(): void
    {
        foreach ([['Apt 2', '#2'], ['Apt 2', 'Unit 2'], ['Suite 200', 'Ste. 200'], ['2nd Fl', 'Floor 2'], ['2nd Fl', 'second floor'], ['Apt 2B', 'apt 2-b']] as [$a, $b]) {
            self::assertSame(100.0, self::pct($this->v2(self::order(['unit' => $a]), self::order(['unit' => $b]))), $a . ' = ' . $b);
        }

        foreach ([['Apt 2', 'Apt 12'], ['Apt 2', '2nd Fl'], ['2nd Fl', '3rd Fl'], ['Bldg 3 Apt 2', 'Apt 2']] as [$a, $b]) {
            self::assertSame(98.5, self::pct($this->v2(self::order(['unit' => $a]), self::order(['unit' => $b]))), $a . ' ≠ ' . $b);
        }
    }

    /**
     * A floor inside the one-line address is the unit ("101 S Bergen Pl 2nd Fl" → street "101 S Bergen Pl",
     * unit "2nd Fl"). No unit field on either side otherwise. Same floor written differently → 100; floor left
     * out → unit missing → 98.50. A street NAME with an ordinal is never a unit: "100 2nd Ave" = "100 2nd
     * Avenue" → 100; "100 3rd Ave" is a different street (50 of 90 in play) → 91.67.
     */
    public function testFloorsAndOrdinalStreetsInTheOneLineAddress(): void
    {
        $bergen = self::order(self::destinationOnly('101 S Bergen Pl 2nd Fl, Freeport, NY 11520, USA'));
        self::assertSame(100.0, self::pct($this->v2($bergen, self::order(self::destinationOnly('101 S Bergen Place, 2nd Floor, Freeport, NY 11520')))));
        self::assertSame(98.5, self::pct($this->v2($bergen, self::order(self::destinationOnly('101 S Bergen Pl, Freeport, NY 11520')))));

        $second = self::order(self::destinationOnly('100 2nd Ave, Freeport, NY 11520, USA'));
        self::assertSame(100.0, self::pct($this->v2($second, self::order(self::destinationOnly('100 2nd Avenue, Freeport, NY 11520')))));
        self::assertSame(91.67, self::pct($this->v2($second, self::order(self::destinationOnly('100 3rd Ave, Freeport, NY 11520')))));
    }

    /** No unit on either side: Street 50, City 15, State 10, ZIP 15 share it. Wrong ZIP: 15/90 of 15 → 97.50. */
    public function testAnAddressFieldBlankOnBothSidesLeavesTheDenominator(): void
    {
        self::assertSame(97.5, self::pct($this->v2(self::order(['unit' => null]), self::order(['unit' => null, 'zip' => '11530']))));
    }

    /** Phone, e-mail, status, totals and card details differ — none of them is scored. */
    public function testAutomaticAndReferenceOnlyFieldsNeverMoveTheScore(): void
    {
        $demo = self::order([
            'phone' => '5165559999', 'email' => 'other@example.test', 'status' => 'pending',
            'subtotal' => '99.00', 'total' => '120.00', 'card' => '4242', 'expiry' => '12/2099', 'billingZip' => '10001',
            'destination' => '1 Elsewhere Road, Albany, NY 12207, USA',
        ]);

        self::assertSame(100.0, self::pct($this->v2(self::order(), $demo)));
    }

    /* ---- 15. Bounds and rounding ------------------------------------------------------------------- */

    /** Every scored field and every line wrong (3 missing + 3 extra lines) → exactly 0, never below. */
    public function testTheScoreIsZeroWhenEverythingIsWrongAndNeverNegative(): void
    {
        $demo = self::order([
            'first' => 'Alex', 'last' => 'Morgan', 'type' => 'pickup', 'payment' => 'card', 'note' => 'Leave at the door',
            'street' => '9 Other Road', 'unit' => '5', 'city' => 'Hempstead', 'state' => 'NJ', 'zip' => '07001',
            'items' => [self::item('Fries', 104, '1'), self::item('Wings', 105, '1'), self::item('Tea', 106, '1')],
        ]);
        $score = $this->v2(self::order(), $demo);

        self::assertSame(0.0, self::pct($score));
        self::assertSame(6, $score->section(ComparisonScorer::ITEMS)?->scoredUnits);
    }

    /** The overall is not rounded inside the engine; pages round it once, the same way (88.888… → 89%). */
    public function testRoundingHappensOnceAtTheEnd(): void
    {
        $score = $this->v2(self::order(), self::order(['items' => self::items(['Egg Roll' => ['qty' => '3']])]));

        self::assertEqualsWithDelta(800 / 9, $score->overall, 1e-9);
        // Every page prints the same whole percentage (Manage Orders, Practice Orders, AI Order Training).
        self::assertSame(89, $score->displayPercent());
    }

    /* ---- 16. No products in the original ----------------------------------------------------------- */

    public function testAnOriginalWithoutProductsIsNeverScored(): void
    {
        foreach ([ItemAvailability::AuthoritativeEmpty, ItemAvailability::Synced] as $availability) {
            foreach ([[], self::items()] as $demoItems) {
                $comparison = (new OrderComparator())->compare(
                    self::order(['items' => []]),
                    self::order(['items' => $demoItems]),
                    OriginalItems::of($availability, []),
                    ScoringPolicy::v2(),
                );
                $score = (new ComparisonScorer())->score($comparison, ScoringPolicy::v2());

                self::assertNull($score->overall);
                self::assertNotNull($score->unavailableReason);
            }
        }
    }

    /** Lines never fetched: nothing to compare, so no score (not a 0, not a 100). */
    public function testUnfetchedOriginalLinesAreNotScored(): void
    {
        $comparison = (new OrderComparator())->compare(self::order(), self::order(), OriginalItems::neverRequested(), ScoringPolicy::v2());

        self::assertNull((new ComparisonScorer())->score($comparison, ScoringPolicy::v2())->overall);
    }

    /* ---- 17. Critical errors are indicators only --------------------------------------------------- */

    public function testCriticalErrorsAreShownButDoNotChangeTheScore(): void
    {
        $score = $this->v2(self::order(), self::order(['type' => 'pickup', 'payment' => 'card', 'street' => '9 Other Road']));

        // Order 10% (2 of 20) + Address 50% (7.5 of 15) + Customer 15 + Items 50 = 74.50 — the plain formula.
        self::assertSame(74.5, self::pct($score));
        self::assertSame(['Wrong order type (pickup / delivery).', 'Wrong payment method.', 'Wrong or missing delivery address.'], $score->criticalErrors);
    }

    /* ---- 18. Version 1 stays exactly as it was ----------------------------------------------------- */

    /**
     * Results submitted before version 2 went live keep the earlier method, unchanged. With no policy
     * (every caller before this change) the comparator and scorer are exactly version 1.
     *
     * A wrong last name, version 1: Customer has four visible fields (first name, last name, e-mail,
     * special instructions), equally weighted → 75%; Customer is 40 of 180 → 22.22 × 0.25 = 5.56 lost
     * → 94.44. Version 2: the name is the whole Customer section (15) → 85.00.
     */
    public function testWithoutAPolicyTheEarlierMethodIsUsedUnchanged(): void
    {
        $original = self::order();
        $demo = self::order(['last' => 'Carver']);
        $items = OriginalItems::of(ItemAvailability::Synced, $original->items);

        $default = (new ComparisonScorer())->score((new OrderComparator())->compare($original, $demo, $items));
        $v1 = (new ComparisonScorer())->score((new OrderComparator())->compare($original, $demo, $items, ScoringPolicy::v1()), ScoringPolicy::v1());

        self::assertSame(ScoringPolicy::V1, $default->version);
        self::assertSame(94.44, self::pct($default));
        self::assertSame($default->overall, $v1->overall);
        self::assertSame([], $default->criticalErrors);
        self::assertSame(85.0, self::pct($this->v2($original, $demo)));
    }

    /* ---- 19. Which policy applies ------------------------------------------------------------------ */

    public function testThePolicyFollowsTheGoLiveSetting(): void
    {
        $notLive = new ScoringPolicies('');
        self::assertFalse($notLive->isUnifiedLive());
        self::assertSame(ScoringPolicy::V1, $notLive->forSubmittedAt(2_000_000_000)->version);
        self::assertSame(ScoringPolicy::V1, $notLive->forSubmittedAt(null)->version);

        $live = new ScoringPolicies('2026-12-08 12:00:00');
        $since = 1_796_731_200; // 2026-12-08 12:00:00 UTC
        self::assertTrue($live->isUnifiedLive());
        self::assertSame(ScoringPolicy::V1, $live->forSubmittedAt($since - 1)->version);
        self::assertSame(ScoringPolicy::V2, $live->forSubmittedAt($since)->version);
        self::assertSame(ScoringPolicy::V2, $live->forSubmittedAt($since + 3600)->version);
        // No submission time: it cannot be proved to be new, so it keeps the earlier method.
        self::assertSame(ScoringPolicy::V1, $live->forSubmittedAt(null)->version);

        // An unreadable setting never rescores history.
        self::assertFalse((new ScoringPolicies('not a date'))->isUnifiedLive());
    }

    /* ---- 20. The consolidator itself --------------------------------------------------------------- */

    public function testTheConsolidatorSumsOnlyTrulyIdenticalLines(): void
    {
        $lines = ItemConsolidator::consolidate([
            self::item('Egg Roll', 101, '0.5'),
            self::item('Egg Roll', 101, '0.5'),
            self::item('Egg Roll', 101, '1', ['Large']),
            self::item('Egg Roll', 101, '1', [], [], 'Extra crispy'),
            self::item('Egg Roll', 101, '1', [], [], 'extra crispy, please'),
        ]);

        self::assertCount(3, $lines);
        self::assertSame(['1', '1', '2'], [$lines[0]->quantityText, $lines[1]->quantityText, $lines[2]->quantityText]);
    }

    /* ---- helpers ----------------------------------------------------------------------------------- */

    /** @var array<string, null> */
    private const NO_ADDRESS = ['street' => null, 'unit' => null, 'city' => null, 'state' => null, 'zip' => null, 'destination' => null];

    private function v2(NormalizedOrder $original, NormalizedOrder $demo): ComparisonScore
    {
        $comparison = (new OrderComparator())->compare(
            $original,
            $demo,
            OriginalItems::of(ItemAvailability::Synced, $original->items),
            ScoringPolicy::v2(),
        );

        return (new ComparisonScorer())->score($comparison, ScoringPolicy::v2());
    }

    private static function pct(ComparisonScore $score): ?float
    {
        return $score->overall === null ? null : round($score->overall, 2);
    }

    private static function r(?float $value): ?float
    {
        return $value === null ? null : round($value, 2);
    }

    /** @return array<string, array{?float, float}> section title => [percent, share], both rounded to 2 */
    private static function sections(ComparisonScore $score): array
    {
        $out = [];

        foreach ([ComparisonScorer::CUSTOMER, ComparisonScorer::ORDER, ComparisonScorer::ADDRESS, ComparisonScorer::ITEMS] as $title) {
            $section = $score->section($title);
            $out[$title] = [self::r($section?->percent), (float) self::r($section?->weight ?? 0.0)];
        }

        return $out;
    }

    /** @return array{street: null, unit: null, city: null, state: null, zip: null, destination: string} */
    private static function destinationOnly(string $line): array
    {
        return ['destination' => $line] + self::NO_ADDRESS;
    }

    /** @param array<string, mixed> $o */
    private static function order(array $o = []): NormalizedOrder
    {
        $d = array_merge([
            'first' => 'Jamie', 'last' => 'Carter', 'phone' => '5165550100', 'email' => 'jamie@example.test', 'note' => 'Ring the bell',
            'type' => 'delivery', 'payment' => 'cash', 'status' => 'completed',
            'street' => '61 Test Avenue', 'unit' => 'Apt 2', 'city' => 'Freeport', 'state' => 'NY', 'zip' => '11520',
            'destination' => '61 Test Avenue, Freeport, NY 11520, USA',
            'subtotal' => '20.00', 'total' => '21.75', 'card' => null, 'expiry' => null, 'billingZip' => null,
            'items' => self::items(),
        ], $o);

        /** @var list<NormalizedItem> $items */
        $items = $d['items'];

        return new NormalizedOrder(
            orderId: 1,
            customer: new NormalizedCustomer(self::s($d['first']), self::s($d['last']), self::s($d['phone']), self::s($d['email']), null, self::s($d['note'])),
            orderType: self::s($d['type']),
            paymentMethod: self::s($d['payment']),
            status: self::s($d['status']),
            address: new NormalizedAddress(self::s($d['street']), self::s($d['unit']), self::s($d['city']), self::s($d['state']), self::s($d['zip']), self::s($d['destination'])),
            totals: new NormalizedTotals(subtotal: self::s($d['subtotal']), total: self::s($d['total'])),
            items: $items,
            cardLastFour: self::s($d['card']),
            expiryDate: self::s($d['expiry']),
            billingZip: self::s($d['billingZip']),
        );
    }

    private static function s(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * The base lines, with per-product changes: `null` removes the line, an array overrides its
     * `qty` / `combos` / `adds` / `instr`.
     *
     * @param array<string, array<string, mixed>|null> $changes
     *
     * @return list<NormalizedItem>
     */
    private static function items(array $changes = []): array
    {
        $base = [
            'Egg Roll' => ['id' => 101, 'qty' => '2', 'combos' => [], 'adds' => [], 'instr' => null],
            'Pizza' => ['id' => 102, 'qty' => '1', 'combos' => ['Large'], 'adds' => ['Extra cheese'], 'instr' => 'Well done'],
            'Soda' => ['id' => 103, 'qty' => '3', 'combos' => [], 'adds' => [], 'instr' => null],
        ];
        $out = [];

        foreach ($base as $name => $line) {
            if (array_key_exists($name, $changes) && $changes[$name] === null) {
                continue;
            }

            $line = array_merge($line, $changes[$name] ?? []);
            /** @var list<string> $combos */
            $combos = $line['combos'];
            /** @var list<string> $adds */
            $adds = $line['adds'];
            $out[] = self::item($name, (int) $line['id'], self::s($line['qty']), $combos, $adds, self::s($line['instr']));
        }

        return $out;
    }

    /**
     * @param list<NormalizedItem>  $items
     * @param array<string, mixed> $change
     *
     * @return list<NormalizedItem>
     */
    private static function with(array $items, string $name, array $change): array
    {
        $out = [];

        foreach ($items as $item) {
            if ($item->name !== $name) {
                $out[] = $item;

                continue;
            }

            /** @var list<string> $combos */
            $combos = $change['combos'] ?? $item->combinations;
            /** @var list<string> $adds */
            $adds = $change['adds'] ?? $item->additions;
            $out[] = self::item($name, (int) $item->productId, $item->quantityText, $combos, $adds, array_key_exists('instr', $change) ? self::s($change['instr']) : $item->instructions);
        }

        return $out;
    }

    /**
     * @param list<string> $combos
     * @param list<string> $adds
     */
    private static function item(string $name, int $id, ?string $qty, array $combos = [], array $adds = [], ?string $instr = null): NormalizedItem
    {
        $signature = static function (array $labels): ?string {
            $labels = array_values(array_filter($labels, static fn(string $l): bool => $l !== ''));
            sort($labels);

            return $labels === [] ? null : strtolower(implode('|', $labels));
        };

        return new NormalizedItem(
            name: $name,
            sn: null,
            quantity: $qty === null ? null : (int) $qty,
            unitPrice: '1.00',
            total: null,
            options: [...$combos, ...$adds],
            instructions: $instr,
            productId: $id,
            productName: $name,
            quantityText: $qty,
            modifierSignature: $signature([...$combos, ...$adds]),
            additions: $adds,
            combinations: $combos,
            additionSignature: $signature($adds),
            combinationSignature: $signature($combos),
        );
    }
}
