<?php

declare(strict_types=1);

/*
 * A SYNTHETIC delivery order for the AI Order Training voice tests (tests/E2E/voice-latency.js and
 * tests/E2E/ai-training-panel.js). Test database only; every name, phone and address is invented.
 *
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training-voice.php            > fixture.json
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training-voice.php --cleanup
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use App\Auth\Infrastructure\NativePasswordHasher;
use App\Environment;
use App\Shared\Infrastructure\Db\DbConnectionFactory;
use App\Shared\Infrastructure\Db\DbParams;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Db\Cache\SchemaCache;

Dotenv\Dotenv::createImmutable(dirname(__DIR__, 2))->safeLoad();
Environment::prepare();

$c = (new DbConnectionFactory(new DbParams(
    host: Environment::string('DB_HOST'),
    port: Environment::int('DB_PORT'),
    name: Environment::string('DB_NAME'),
    user: Environment::string('DB_USER'),
    password: Environment::string('DB_PASSWORD'),
    charset: Environment::string('DB_CHARSET'),
    socket: Environment::string('DB_SOCKET'),
), new SchemaCache(new ArrayCache())))->create();

if (!str_ends_with((string) $c->createCommand('SELECT DATABASE()')->queryScalar(), '_test')) {
    fwrite(STDERR, "Refusing: not a *_test database.\n");
    exit(1);
}

const STORE = 987655906;
const ORDER = 8501;
const PICKUP_ORDER = 8502;
const ADMIN = '__kf_e2e_voice_admin__';
const ADMIN_PASSWORD = 'VoiceE2ePassw0rd!only';
const HOST = 'aot-voice-e2e.order58.com';

$c->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => STORE])->execute();
$c->createCommand()->delete('{{%order_testing_demo_orders}}', ['store_source_id' => STORE])->execute();
$c->createCommand()->delete('{{%order_testing_attempts}}', ['store_source_id' => STORE])->execute();
$c->createCommand()->delete('{{%ai_training_original_order_items}}', ['store_account_id' => STORE])->execute();
$c->createCommand()->delete('{{%ai_training_original_orders}}', ['account_id' => STORE])->execute();
$c->createCommand()->delete('{{%order58_stores}}', ['source_id' => STORE])->execute();
if ($c->getTableSchema('{{%impersonation_sessions}}') !== null) {
    $c->createCommand()->delete('{{%impersonation_sessions}}', ['admin_username' => ADMIN])->execute();
}
$c->createCommand()->delete('{{%admin_users}}', ['username' => ADMIN])->execute();

if (in_array('--cleanup', $argv, true)) {
    echo "voice fixture removed\n";

    return;
}

$now = gmdate('Y-m-d H:i:s');
$created = time() - 7200;

$c->createCommand()->insert('{{%admin_users}}', [
    'username' => ADMIN, 'password_hash' => (new NativePasswordHasher())->hash(ADMIN_PASSWORD), 'created_at' => $now, 'updated_at' => $now,
])->execute();
$c->createCommand()->insert('{{%order58_stores}}', [
    'source_id' => STORE, 'name' => 'Voice Test Kitchen', 'company' => 'KFVOICE', 'host' => HOST, 'active' => 1,
    'sync_hash' => str_repeat('0', 64), 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
])->execute();

/** @param list<array<string, mixed>> $items */
$order = static function (int $id, string $type, string $payment, array $reservation, ?array $shipping, array $items) use ($c, $now, $created): array {
    $raw = [];
    $rows = [];
    foreach ($items as $i => $item) {
        $data = json_encode(['product' => ['id' => $item['product'], 'name' => $item['name'], 'sn' => 'V-' . $item['product']], 'additionals' => [], 'combinations' => []], JSON_THROW_ON_ERROR);
        $raw[] = ['id' => $item['id'], 'name' => $item['name'], 'qty' => $item['qty'], 'desc' => '', 'price' => $item['price'], 'order_id' => $id, 'product_id' => $item['product'], 'data' => $data];
        $rows[] = [
            'store_account_id' => STORE, 'source_order_id' => $id, 'source_item_id' => $item['id'], 'name' => $item['name'],
            'qty' => $item['qty'], 'desc' => '', 'price' => $item['price'], 'data' => $data, 'position' => $i,
            'comparison_json' => json_encode([
                'qty' => $item['qty'], 'deleted' => false, 'matchKey' => 'p:' . $item['product'], 'productId' => $item['product'],
                'productSn' => 'V-' . $item['product'], 'unitPrice' => (float) $item['price'], 'additionals' => $item['additionals'] ?? [],
                'displayName' => $item['name'], 'productName' => $item['name'], 'combinations' => $item['combinations'] ?? [], 'instructions' => $item['instructions'] ?? '',
            ], JSON_THROW_ON_ERROR),
            'content_hash' => hash('sha256', $id . '-' . $item['id']), 'created_at' => $now, 'updated_at' => $now,
        ];
    }
    $data = ['reservation' => $reservation] + ($shipping === null ? [] : ['shipping' => $shipping]);
    $payload = ['id' => $id, 'type' => $type, 'payment_method' => $payment, 'total_amount' => '26.55', 'account_id' => STORE, 'created_at' => $created,
        'timezone' => 'America/New_York', 'data' => json_encode($data, JSON_THROW_ON_ERROR), 'items' => $raw];
    $c->createCommand()->insert('{{%ai_training_original_orders}}', [
        'account_id' => STORE, 'source_order_id' => $id, 'type' => $type, 'reservation_phone' => $reservation['phone'], 'total_amount' => '26.55',
        'timezone' => 'America/New_York', 'source_created_at' => $created, 'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
        'content_hash' => hash('sha256', 'voice-' . $id), 'items_status' => 'SYNCED', 'items_count' => count($items),
        'first_synced_at' => $now, 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ])->execute();
    foreach ($rows as $row) {
        $c->createCommand()->insert('{{%ai_training_original_order_items}}', $row)->execute();
    }

    return $payload;
};

// Delivery, credit card, a combination, additions and a special instruction — all invented.
$deliveryPayload = $order(
    ORDER,
    'delivery',
    'credit card',
    ['first_name' => 'Jamie', 'last_name' => 'Carter', 'phone' => '5165550142', 'instruction' => 'Please ring the doorbell.'],
    ['street2' => 'Apt 2', 'city' => 'Freeport', 'state' => 'NY', 'zipcode' => '11520', 'destination_address' => '61 Test Avenue, Freeport, NY 11520, USA'],
    [
        ['id' => 850101, 'product' => 701, 'name' => 'Boneless Spare Ribs', 'qty' => 1, 'price' => '16.50',
            'combinations' => [['attributeName' => 'Combination With', 'optionName' => 'Shrimp Fried Rice']],
            'additionals' => [['name' => 'Add / Extra', 'optionName' => 'Add egg', 'qty' => 1], ['name' => 'More Sauce', 'optionName' => 'Extra BBQ Sauce All Over', 'qty' => 1]],
            'instructions' => 'Well done, please.'],
        ['id' => 850102, 'product' => 702, 'name' => 'Apple Snapple', 'qty' => 2, 'price' => '2.75'],
    ],
);
// Pickup, cash, no last name and no instructions — to check nothing missing is invented.
$order(PICKUP_ORDER, 'take-out', 'cash', ['first_name' => 'Riley', 'phone' => '5165550199'], null, [
    ['id' => 850201, 'product' => 711, 'name' => 'General Tso Chicken', 'qty' => 2, 'price' => '13.95',
        'combinations' => [['attributeName' => 'Size', 'optionName' => 'Large']], 'additionals' => [['name' => 'Spicy', 'optionName' => 'Extra spicy', 'qty' => 1]]],
    ['id' => 850202, 'product' => 712, 'name' => 'Egg Roll', 'qty' => 3, 'price' => '1.75'],
]);

echo json_encode(['admin' => ADMIN, 'adminPassword' => ADMIN_PASSWORD, 'store' => STORE, 'order' => ORDER, 'pickupOrder' => PICKUP_ORDER,
    'demoId' => 16645399, 'demoTemplate' => $deliveryPayload], JSON_THROW_ON_ERROR) . "\n";
