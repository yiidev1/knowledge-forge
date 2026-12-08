<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use App\Training\Application\Session\RealtimeConnector;
use PHPUnit\Framework\TestCase;

/**
 * The AI customer's instructions (version 2): only what the original order holds, each choice with its own
 * item, nothing invented for a missing field, no card data, and the closing rules.
 */
final class CustomerInstructionsTest extends TestCase
{
    private const DELIVERY = [
        'version' => 2,
        'orderType' => 'delivery',
        'name' => 'Jamie Carter',
        'phone' => '516-555-0142',
        'address' => ['line' => '61 Test Avenue, Freeport, NY 11520', 'unit' => 'Apt 2'],
        'payment' => 'credit card',
        'note' => 'Please ring the doorbell.',
        'items' => [
            ['qty' => 1, 'name' => 'Boneless Spare Ribs', 'details' => ['Combination With: Shrimp Fried Rice', 'Add / Extra: Add egg']],
            ['qty' => 2, 'name' => 'Apple Snapple', 'details' => []],
        ],
    ];

    public function testTheRealOrderAndDetailsAreAllThere(): void
    {
        $text = RealtimeConnector::instructionsV2(self::DELIVERY);

        self::assertStringContainsString('place a delivery order', $text);
        self::assertStringContainsString('Your name: Jamie Carter.', $text);
        self::assertStringContainsString('Your phone number: 516-555-0142.', $text);
        self::assertStringContainsString('Delivery address: 61 Test Avenue, Freeport, NY 11520 (Apt 2).', $text);
        self::assertStringContainsString('Payment: credit card.', $text);
        self::assertStringContainsString('Please ring the doorbell.', $text);
    }

    /** Choices stay with their item: they are listed under it, never in a flat list for the whole order. */
    public function testEachChoiceStaysWithItsItem(): void
    {
        $text = RealtimeConnector::instructionsV2(self::DELIVERY);

        self::assertMatchesRegularExpression('/1\. Boneless Spare Ribs — quantity 1\n\s+choices for THIS item: Combination With: Shrimp Fried Rice; Add \/ Extra: Add egg/', $text);
        self::assertStringContainsString('2. Apple Snapple — quantity 2 (no choices)', $text);
    }

    public function testNoCardDataIsEverAsked(): void
    {
        $text = RealtimeConnector::instructionsV2(self::DELIVERY);

        self::assertStringContainsString('never say or invent any card number, expiry or security code', $text);
        self::assertDoesNotMatchRegularExpression('/\b\d{12,19}\b/', $text);
    }

    /** A field the order does not have is said to be missing — never filled in. */
    public function testMissingFieldsAreNeverInvented(): void
    {
        $text = RealtimeConnector::instructionsV2(['version' => 2, 'orderType' => 'delivery', 'name' => null, 'phone' => null, 'address' => null, 'payment' => null, 'note' => null, 'items' => [['qty' => 1, 'name' => 'Egg Roll', 'details' => []]]]);

        self::assertStringContainsString('Your name: not on the order', $text);
        self::assertStringContainsString('never make up a name', $text);
        self::assertStringContainsString('Phone: not on the order', $text);
        self::assertStringContainsString('Delivery address: not on the order', $text);
        self::assertStringContainsString('Payment: not decided', $text);
        self::assertStringNotContainsString('555-01', $text, 'no invented phone');
    }

    public function testPickupSaysNoAddressAndCashAtPickup(): void
    {
        $text = RealtimeConnector::instructionsV2(['version' => 2, 'orderType' => 'pickup', 'name' => 'Riley', 'phone' => '516-555-0199', 'address' => null, 'payment' => 'cash', 'note' => null, 'items' => [['qty' => 3, 'name' => 'Egg Roll', 'details' => []]]]);

        self::assertStringContainsString('place a pickup order', $text);
        self::assertStringNotContainsString('Delivery address', $text);
        self::assertStringContainsString('Payment: cash at pickup.', $text);
    }

    /** The closing rules: never end on a keyword; check the order first; a structured end signal. */
    public function testClosingRules(): void
    {
        $text = RealtimeConnector::instructionsV2(self::DELIVERY);

        self::assertStringContainsString('Never call end_call just because someone said "thank you", "okay" or "anything else".', $text);
        self::assertStringContainsString('first check the order above', $text);
        self::assertStringContainsString('Never narrate or announce what you are about to do', $text);
        self::assertStringContainsString('Never mention any order number', $text);
    }
}
