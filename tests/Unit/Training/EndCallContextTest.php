<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use App\Training\Application\Session\EndCallContext;
use PHPUnit\Framework\TestCase;

/**
 * Owner, 2026-12-10: a call ends like a real one — when the employee has wrapped up and the customer has said its
 * order, the AI may hang up at once (no Practice Order needed for the CALL to end). Otherwise it gets one check.
 */
final class EndCallContextTest extends TestCase
{
    private const ITEMS = [
        ['qty' => 1, 'name' => 'Boneless Spare Ribs', 'details' => ['Combination With: Shrimp Fried Rice']],
        ['qty' => 2, 'name' => 'Apple Snapple', 'details' => []],
        ['qty' => 1, 'name' => "General Tso's Chicken (Lg)", 'details' => []],
    ];

    public function testTheEmployeesWrapUpIsRecognised(): void
    {
        foreach (['I have to end the call now.', 'Sorry, we are closing right now.', 'I need to hang up, sorry.', 'The kitchen is closed, we can’t take any order.'] as $line) {
            self::assertTrue(EndCallContext::employeeEndsTheCall($line), $line);
        }
        foreach (['I need to go ahead and enter that.', 'Okay, bye.', 'Thank you.', 'Hold on, I am going to check.'] as $line) {
            self::assertFalse(EndCallContext::employeeEndsTheCall($line), $line);
        }
        foreach (['Okay, thank you, bye!', 'Goodbye.', 'Thank you for calling, have a nice day.', 'It will be ready in 20 minutes.', "Your order's placed.", 'Your order is complete, thank you.', 'I need to end the call now.', 'Sorry, we have to go.', 'Alright, you are all set.', 'Thanks for your order!', 'Take care.'] as $line) {
            self::assertTrue(EndCallContext::employeeWrappedUp($line), $line);
        }
        foreach (['Anything else?', 'What size would you like?', 'Thank you.', 'Okay.', 'So that is two spare ribs, right?', 'Can I get your phone number?', 'Is that all?', ''] as $line) {
            self::assertFalse(EndCallContext::employeeWrappedUp($line), $line);
        }
    }

    public function testEveryItemMustHaveBeenSaid(): void
    {
        $all = ['Hi, can I get the boneless spare ribs?', 'And two Snapples.', "Oh, and a large General Tso's."];
        self::assertTrue(EndCallContext::everyItemMentioned(self::ITEMS, $all));
        // Shortened or glued words still count (one distinctive word is enough).
        self::assertTrue(EndCallContext::everyItemMentioned(self::ITEMS, ['spare rib please', 'snapple', 'the tso chicken']));
        // An item never mentioned, or nothing ordered at all, is not a finished order.
        self::assertFalse(EndCallContext::everyItemMentioned(self::ITEMS, ['Can I get the boneless spare ribs?', 'Two Snapples.']));
        self::assertFalse(EndCallContext::everyItemMentioned(self::ITEMS, ['Hello.', 'Bye, thank you.']));
        // Sizes, combinations and filler words are not an item's name ("large" alone is not General Tso's).
        self::assertFalse(EndCallContext::everyItemMentioned([['name' => "General Tso's Chicken (Lg)"]], ['A large, please.']));
        // An item with nothing to recognise it by never holds a call open.
        self::assertTrue(EndCallContext::everyItemMentioned([['name' => 'Lg'], ['name' => '']], []));
    }

    /** Live round 4 (2026-12-10): the customer objected once, the employee still ended the call — it may hang up. */
    public function testTheEmployeeInsistingOrEndingTheCallIsFinal(): void
    {
        $objected = ['Can I get a shrimp egg roll?', 'Oh, wait — I haven’t placed my whole order yet. One moment, I still have another item.', 'Okay, thanks, bye.'];
        self::assertTrue(EndCallContext::concluded(self::ITEMS, $objected, 'Sorry, we are closing right now. Goodbye.'));
        self::assertTrue(EndCallContext::concluded(self::ITEMS, ['Hi, I’d like to order.', 'Okay, thanks, bye.'], 'I am sorry, I have to end the call now. Goodbye.'));
        // A first, casual goodbye before anything was ordered is not that: one check first.
        self::assertFalse(EndCallContext::concluded(self::ITEMS, ['Hi, I’d like to place an order, please.', 'Bye!'], 'Okay, bye.'));
        self::assertTrue(EndCallContext::customerObjected(['Actually, I haven’t ordered yet.']));
        self::assertFalse(EndCallContext::customerObjected(['Two egg rolls, please.', 'No, that’s all, thanks.']));
    }

    public function testConcludedNeedsBothTheWrapUpAndTheOrder(): void
    {
        $all = ['spare ribs', 'two snapples', "general tso's"];
        self::assertTrue(EndCallContext::concluded(self::ITEMS, $all, 'Okay, it will be ready in 20 minutes. Bye!'));
        // The reported call: "Bye, thank you" before any order → not concluded (one check).
        self::assertFalse(EndCallContext::concluded(self::ITEMS, ['Hello.'], 'Bye, thank you.'));
        // The whole order said, but the employee is still reading it back → not concluded (the customer waits).
        self::assertFalse(EndCallContext::concluded(self::ITEMS, $all, 'So that is the spare ribs, two Snapples and the chicken, right?'));
    }
}
