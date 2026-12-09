<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use App\Training\Application\Session\ReadBackCheck;
use PHPUnit\Framework\TestCase;

/**
 * The read-back comparison Gemini's customer asks for (`check_read_back`). The orders and wrong read-backs are the
 * ones used on the live calls of 2026-12-09, where Gemini named only half of what a read-back left out.
 */
final class ReadBackCheckTest extends TestCase
{
    private const ORDER = [
        ['qty' => 2, 'name' => 'Chicken Lo Mein', 'details' => ['Size: Small', 'Special instruction: Extra spicy.']],
        ['qty' => 2, 'name' => 'Sweet & Sour Chicken', 'details' => ['Combination With: Roast Pork fried rice', 'No / Not: No veggies in the fried rice', 'Side Dish: Egg Roll']],
        ['qty' => 1, 'name' => 'Sweet & Sour Chicken', 'details' => ['Combination With: Chicken Lo Mein', 'No / Not: No veggies in the lo mein', 'Side Dish: Egg Roll']],
        ['qty' => 1, 'name' => 'Chicken w. Broccoli', 'details' => ['Size: Large', 'Combination With: White Rice', 'Extra: Extra chicken']],
        ['qty' => 1, 'name' => 'Roast Pork Fried Rice', 'details' => ['Size: Large', 'No / Not: No veggies']],
    ];

    /** The planted mistakes: a wrong quantity, a wrong size, a left-out instruction and a left-out side. */
    public function testAWrongReadBackGetsEveryWrongValueAndEveryOmission(): void
    {
        $result = ReadBackCheck::compare(self::ORDER, ['whole_order' => true, 'items' => [
            ['name' => 'Chicken Lo Mein', 'quantity' => 3, 'details' => ['large']],
            ['name' => 'Sweet and Sour Chicken', 'quantity' => 2, 'details' => ['Roast Pork fried rice', 'no veggies in the fried rice']],
            ['name' => 'Sweet and Sour Chicken', 'quantity' => 1, 'details' => ['Chicken Lo Mein', 'no veggies in the lo mein', 'egg roll']],
            ['name' => 'Chicken with Broccoli', 'quantity' => 1, 'details' => ['large', 'white rice', 'extra chicken']],
            ['name' => 'Roast Pork Fried Rice', 'quantity' => 1, 'details' => ['large', 'no veggies']],
        ]]);

        self::assertFalse($result['matches']);
        self::assertSame([
            'Chicken Lo Mein: you want 2, not 3.',
            'Chicken Lo Mein: they said "large", which you did not ask for.',
            'Chicken Lo Mein: they left out "Extra spicy".',
            'Chicken Lo Mein: they left out "Small".',
            'Sweet & Sour Chicken: they left out "Egg Roll".',
        ], $result['corrections']);
        self::assertSame([
            '2 × Chicken Lo Mein — Small; Extra spicy',
            '2 × Sweet & Sour Chicken — Roast Pork fried rice; No veggies in the fried rice; Egg Roll',
        ], $result['your_items']);
        self::assertStringContainsString('ONE short, natural reply', $result['say']);
    }

    /** Said differently (abbreviations, folded into one entry or into the name, plural/singular) is still said. */
    public function testARightReadBackInOtherWordsMatches(): void
    {
        $result = ReadBackCheck::compare(self::ORDER, ['whole_order' => true, 'items' => [
            ['name' => 'Chicken Lo Mein', 'quantity' => 2, 'details' => ['sm', 'extra spicy']],
            ['name' => 'Sweet and Sour Chicken', 'quantity' => 2, 'details' => ['with pork fried rice, no veg, egg roll']],
            ['name' => 'Sweet & Sour Chicken', 'quantity' => 1, 'details' => ['with chicken lo mein', 'no veggies', 'egg rolls']],
            ['name' => 'Chicken Broccoli', 'quantity' => 1, 'details' => ['lg with white rice', 'extra chicken']],
            ['name' => 'large Roast Pork Fried Rice', 'quantity' => 1, 'details' => ['no vegetables']],
        ]]);

        self::assertTrue($result['matches'], json_encode($result['corrections'] ?? []));
        self::assertStringContainsString('Yes, that\'s right.', $result['say']);
    }

    /** "Egg roll" is not "add egg": words are counted, so one egg cannot stand for two facts. */
    public function testOneWordCannotStandForTwoFacts(): void
    {
        $order = [['qty' => 2, 'name' => 'Crispy Chicken w. Garlic Sauce', 'details' => ['Combination With: Roast Pork fried rice', 'Add: Add egg', 'Add: Add veggies', 'Side Dish: Egg Roll', 'Special instruction: Well done, please.']]];

        $left = ReadBackCheck::compare($order, ['whole_order' => true, 'items' => [
            ['name' => 'Crispy Chicken with Garlic Sauce', 'quantity' => 2, 'details' => ['Roast Pork fried rice', 'add veggies', 'egg roll', 'well done']],
        ]]);
        self::assertSame(['Crispy Chicken w. Garlic Sauce: they left out "Add egg".'], $left['corrections']);

        $all = ReadBackCheck::compare($order, ['whole_order' => true, 'items' => [
            ['name' => 'Crispy Chicken combos', 'quantity' => 2, 'details' => ['pork fried rice, add egg and veggies, egg roll', 'well done please']],
        ]]);
        self::assertTrue($all['matches'], json_encode($all['corrections'] ?? []));
    }

    /** A read-back of part of the order: only wrong things count, never what it has not reached yet (section 5). */
    public function testAPartialReadBackReportsOnlyWrongThings(): void
    {
        self::assertTrue(ReadBackCheck::compare(self::ORDER, ['whole_order' => false, 'items' => [
            ['name' => 'Chicken Lo Mein', 'quantity' => 2, 'details' => []],
        ]])['matches']);

        $wrong = ReadBackCheck::compare(self::ORDER, ['whole_order' => false, 'items' => [
            ['name' => 'Chicken Lo Mein', 'quantity' => 2, 'details' => ['small', 'mild']],
            ['name' => 'Wonton Soup', 'quantity' => 1, 'details' => []],
        ]]);
        self::assertSame([
            'Chicken Lo Mein: they said "mild", which you did not ask for.',
            'They said "Wonton Soup", which you did not order.',
        ], $wrong['corrections']);
    }

    /** A whole read-back that leaves out an item, or a quantity of more than one. */
    public function testAWholeReadBackNamesAMissingItemAndAnUnsaidQuantity(): void
    {
        $order = [
            ['qty' => 1, 'name' => 'Plain Broccoli', 'details' => ['Size: Pint', 'Combination With: White Rice']],
            ['qty' => 4, 'name' => 'Shrimp Roll', 'details' => []],
            ['qty' => 1, 'name' => '2 Cans Soda', 'details' => []],
        ];

        $result = ReadBackCheck::compare($order, ['whole_order' => true, 'items' => [
            ['name' => 'Plain Broccoli', 'quantity' => 1, 'details' => ['Pt', 'white rice']],
            ['name' => 'Shrimp Rolls', 'quantity' => 0, 'details' => []],
        ]]);

        self::assertSame([
            'Shrimp Roll: you want 4 (they did not say how many).',
            'They left out 1 × 2 Cans Soda.',
        ], $result['corrections']);
    }

    /** A side named on its own is part of an item, not something the customer did not order. Bad input is safe. */
    public function testASideNamedAloneAndBadInput(): void
    {
        $order = [['qty' => 1, 'name' => 'General Tso\'s Chicken', 'details' => ['Combination With: Roast Pork fried rice', 'Side Dish: Egg Roll']]];

        self::assertTrue(ReadBackCheck::compare($order, ['whole_order' => true, 'items' => [
            ['name' => 'General Tso Chicken', 'quantity' => 1, 'details' => ['egg roll']],
            ['name' => 'Roast pork fried rice', 'quantity' => 1, 'details' => []],
        ]])['matches']);

        self::assertTrue(ReadBackCheck::compare($order, [])['matches'], 'nothing heard, not the whole order: nothing to correct');
        self::assertFalse(ReadBackCheck::compare($order, ['whole_order' => true, 'items' => 'nonsense'])['matches']);
        self::assertTrue(ReadBackCheck::compare([], ['whole_order' => true, 'items' => [['name' => '', 'details' => [5, []]]]])['matches']);
    }
}
