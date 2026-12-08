<?php

declare(strict_types=1);

namespace App\Tests\Integration\Training;

use App\Tests\Support\IntegrationDb;
use App\Training\Application\Session\ExpectedOrderReader;
use App\Training\Domain\OrderSource;
use Codeception\Test\Unit;
use Yiisoft\Db\Connection\ConnectionInterface;

use function gmdate;
use function json_encode;
use function str_ends_with;
use function str_repeat;

/**
 * The AI customer's scenario comes from the original order only — read through the comparison's own
 * normalizer — with nothing invented for a missing field and no card data. Synthetic data only.
 */
final class CustomerScenarioTest extends Unit
{
    private const STORE = 987655907;

    private ConnectionInterface $connection;

    protected function _before(): void
    {
        $this->connection = IntegrationDb::connectOrSkip();

        if (!str_ends_with((string) $this->connection->createCommand('SELECT DATABASE()')->queryScalar(), '_test')) {
            self::markTestSkipped('Writes rows; run with DB_NAME set to a *_test database.');
        }

        $this->cleanup();
    }

    protected function _after(): void
    {
        if (isset($this->connection)) {
            $this->cleanup();
        }
    }

    public function testADeliveryOrderGivesTheRealCustomerAddressAndPayment(): void
    {
        $this->order(9101, 'delivery', 'Credit Card', [
            'reservation' => ['first_name' => 'Jamie', 'last_name' => 'Carter', 'phone' => '+1 (516) 555-0142', 'instruction' => 'Ring the bell.'],
            'shipping' => ['street2' => 'Apt 2', 'city' => 'Freeport', 'state' => 'NY', 'zipcode' => '11520', 'destination_address' => '61 Test Avenue, Freeport, NY 11520, USA'],
        ], '4242');

        $scenario = (new ExpectedOrderReader($this->connection))->read(OrderSource::Original, self::STORE, 9101, 'seed')['scenario'] ?? null;

        self::assertIsArray($scenario);
        self::assertSame(2, $scenario['version']);
        self::assertSame('delivery', $scenario['orderType']);
        self::assertSame('Jamie Carter', $scenario['name']);
        self::assertSame('516-555-0142', $scenario['phone']);
        self::assertSame(['line' => '61 Test Avenue, Freeport, NY 11520', 'unit' => 'Apt 2'], $scenario['address']);
        self::assertSame('credit card', $scenario['payment']);
        self::assertSame('Ring the bell.', $scenario['note']);
        self::assertStringNotContainsString('4242', (string) json_encode($scenario), 'no card digits reach the customer');
        self::assertSame([['qty' => 1, 'name' => 'Boneless Spare Ribs', 'details' => ['Combination With: Shrimp Fried Rice', 'Add / Extra: Add egg']]], $scenario['items']);
    }

    public function testMissingFieldsStayMissing(): void
    {
        $this->order(9102, 'take-out', null, ['reservation' => ['phone' => '5165550199']], null);

        $scenario = (new ExpectedOrderReader($this->connection))->read(OrderSource::Original, self::STORE, 9102, 'seed')['scenario'] ?? null;

        self::assertIsArray($scenario);
        self::assertSame('pickup', $scenario['orderType']);
        self::assertNull($scenario['name'], 'no invented name');
        self::assertNull($scenario['address']);
        self::assertNull($scenario['payment'], 'no invented payment method');
        self::assertNull($scenario['note']);
        self::assertSame('516-555-0199', $scenario['phone']);
    }

    /**
     * Card data typed into a free-text field (the order note, an item instruction) never reaches the AI
     * provider: card-like numbers, security codes and expiry dates are removed; the rest of the text stays.
     */
    public function testCardDataInFreeTextIsRemoved(): void
    {
        $this->order(9103, 'delivery', 'Credit Card', [
            'reservation' => ['first_name' => 'Jamie', 'phone' => '5165550142', 'instruction' => 'Card 4111 1111 1111 1111 exp 12/29 cvv 123. Ring the bell, call 516-555-0142.'],
        ], '1111');
        $this->connection->createCommand()->update('{{%ai_training_original_order_items}}', [
            'comparison_json' => json_encode(['qty' => 1, 'deleted' => false, 'productName' => 'Egg Roll', 'combinations' => [], 'additionals' => [],
                'instructions' => 'pay with 4111-1111-1111-1111, security code 987, expiry 01/2030']),
        ], ['store_account_id' => self::STORE, 'source_order_id' => 9103])->execute();

        $scenario = (new ExpectedOrderReader($this->connection))->read(OrderSource::Original, self::STORE, 9103, 'seed')['scenario'] ?? null;

        self::assertIsArray($scenario);
        self::assertSame('Card [removed] [removed] [removed]. Ring the bell, call 516-555-0142.', $scenario['note']);
        self::assertSame(['Special instruction: pay with [removed], [removed], [removed]'], $scenario['items'][0]['details']);
        $all = (string) json_encode($scenario);
        foreach (['4111', '12/29', '123.', '987', '01/2030'] as $secret) {
            self::assertStringNotContainsString($secret, $all, $secret . ' reached the customer');
        }
        self::assertSame('516-555-0142', $scenario['phone'], 'a phone number is not card data');
    }

    /** @param array<string, mixed> $data */
    private function order(int $id, string $type, ?string $payment, array $data, ?string $lastFour): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $payload = ['id' => $id, 'type' => $type, 'account_id' => self::STORE, 'data' => json_encode($data), 'items' => []]
            + ($payment === null ? [] : ['payment_method' => $payment])
            + ($lastFour === null ? [] : ['card_last4' => $lastFour]);
        $this->connection->createCommand()->insert('{{%ai_training_original_orders}}', [
            'account_id' => self::STORE, 'source_order_id' => $id, 'type' => $type, 'reservation_phone' => '5165550142', 'total_amount' => '1.00',
            'timezone' => 'America/New_York', 'source_created_at' => 1765000000, 'payload_json' => json_encode($payload),
            'content_hash' => str_repeat('a', 64), 'items_status' => 'SYNCED', 'items_count' => 1,
            'first_synced_at' => $now, 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
        $this->connection->createCommand()->insert('{{%ai_training_original_order_items}}', [
            'store_account_id' => self::STORE, 'source_order_id' => $id, 'source_item_id' => $id * 10, 'name' => 'Boneless Spare Ribs',
            'qty' => 1, 'desc' => '', 'price' => '16.50', 'data' => '{}', 'position' => 0,
            'comparison_json' => json_encode(['qty' => 1, 'deleted' => false, 'productName' => 'Boneless Spare Ribs',
                'combinations' => [['attributeName' => 'Combination With', 'optionName' => 'Shrimp Fried Rice']],
                'additionals' => [['name' => 'Add / Extra', 'optionName' => 'Add egg', 'qty' => 1]], 'instructions' => '']),
            'content_hash' => str_repeat('b', 64), 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    private function cleanup(): void
    {
        $this->connection->createCommand()->delete('{{%ai_training_original_order_items}}', ['store_account_id' => self::STORE])->execute();
        $this->connection->createCommand()->delete('{{%ai_training_original_orders}}', ['account_id' => self::STORE])->execute();
    }
}
