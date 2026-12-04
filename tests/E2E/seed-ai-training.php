<?php

declare(strict_types=1);

/**
 * Fixtures for the AI Order Training browser check: an administrator, one store with a trusted host,
 * two Original Orders (one ready, one without a phone) and one Case Order that duplicates the first.
 *
 * And the two Order58 realms, which no suite can sign into (their login asks Order58): an operation
 * user and an agent in the local mirror, each with a session file written straight into PHP's session
 * directory, so the browser can present them. A second store with no practice material is outside the
 * agent's scope.
 *
 * Refuses any database whose name does not end in `_test` — it writes rows.
 *
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training.php > <scratch>/fixtures-ai-training.json
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training.php --cleanup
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
    fwrite(STDERR, "Refusing: set DB_NAME to a *_test database.\n");
    exit(1);
}

const ADMIN = '__kf_e2e_ai_training_admin__';
const PASSWORD = 'E2EAiTrainingPassw0rd!secure';
const STORE = 987655991;
const HOST = 'aot-e2e.order58.com';
const PHONE = '5559870099';
const CREATED = 4102506000; // noon, 2100-01-01, New York: these rows lead the list
const OTHER_STORE = 987655992;
const AGENT_ID = 987655997;
const OPERATION_ID = 987655998;
const SESSIONS = ['agent' => 'kfaote2eagent0000000000000000001', 'operation' => 'kfaote2eoperation000000000000001'];

// Scoped to this fixture's own rows; never a blanket delete.
$c->createCommand()->delete('{{%admin_users}}', ['username' => ADMIN])->execute();
$c->createCommand()->delete('{{%order58_agents}}', ['admin_id' => [AGENT_ID, OPERATION_ID]])->execute();
foreach ([STORE, OTHER_STORE] as $store) {
    $sessions = $c->createCommand('SELECT id FROM {{%order58_call_sessions}} WHERE store_source_id = :s', [':s' => $store])->queryColumn();
    if ($sessions !== []) {
        $c->createCommand()->delete('{{%order58_call_recordings}}', ['session_id' => $sessions])->execute();
    }
    $c->createCommand()->delete('{{%order58_call_sessions}}', ['store_source_id' => $store])->execute();
    $c->createCommand()->delete('{{%order_testing_attempts}}', ['store_source_id' => $store])->execute();
    $c->createCommand()->delete('{{%ai_training_sync_jobs}}', ['account_id' => $store])->execute();
    $c->createCommand()->delete('{{%ai_training_original_orders}}', ['account_id' => $store])->execute();
    $c->createCommand()->delete('{{%order58_orders}}', ['account_id' => $store])->execute();
    $c->createCommand()->delete('{{%order58_stores}}', ['source_id' => $store])->execute();
}
$sessionDir = (string) ini_get('session.save_path');
foreach (SESSIONS as $sid) {
    @unlink($sessionDir . '/sess_' . $sid);
}

if (in_array('--cleanup', $argv, true)) {
    echo "ai training fixture removed\n";

    return;
}

$now = gmdate('Y-m-d H:i:s');
$c->createCommand()->insert('{{%admin_users}}', [
    'username' => ADMIN,
    'password_hash' => (new NativePasswordHasher())->hash(PASSWORD),
    'created_at' => $now,
    'updated_at' => $now,
])->execute();

$c->createCommand()->insert('{{%order58_stores}}', [
    'source_id' => STORE,
    'name' => 'AOT Browser Fixture Store',
    'company' => 'KFAOT',
    'host' => HOST,
    'active' => 1,
    'sync_hash' => str_repeat('0', 64),
    'synced_at' => $now,
    'created_at' => $now,
    'updated_at' => $now,
])->execute();

foreach ([[8001, 'take-out', PHONE, CREATED + 20], [8002, 'delivery', null, CREATED + 10]] as [$order, $type, $phone, $created]) {
    $c->createCommand()->insert('{{%ai_training_original_orders}}', [
        'account_id' => STORE,
        'source_order_id' => $order,
        'type' => $type,
        'reservation_phone' => $phone,
        'timezone' => 'America/New_York',
        'source_created_at' => $created,
        'payload_json' => '{}',
        'content_hash' => hash('sha256', (string) $order),
        'items_status' => 'SYNCED',
        'items_count' => 1,
        'first_synced_at' => $now,
        'synced_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ])->execute();
}

$c->createCommand()->insert('{{%order58_orders}}', [
    'account_id' => STORE,
    'source_order_id' => 8001,
    'type' => 'take-out',
    'reservation_phone' => PHONE,
    'timezone' => 'America/New_York',
    'source_created_at' => CREATED + 20,
    'payload_json' => '{}',
    'content_hash' => str_repeat('0', 64),
    'synced_at' => $now,
    'created_at' => $now,
    'updated_at' => $now,
])->execute();

// The store outside the agent's scope: an Original Order, but nothing to practise on.
$c->createCommand()->insert('{{%order58_stores}}', [
    'source_id' => OTHER_STORE,
    'name' => 'AOT Browser Out Of Scope Store',
    'host' => 'aot-e2e-other.order58.com',
    'active' => 1,
    'sync_hash' => str_repeat('0', 64),
    'synced_at' => $now,
    'created_at' => $now,
    'updated_at' => $now,
])->execute();
$c->createCommand()->insert('{{%ai_training_original_orders}}', [
    'account_id' => OTHER_STORE,
    'source_order_id' => 8101,
    'type' => 'take-out',
    'reservation_phone' => PHONE,
    'timezone' => 'America/New_York',
    'source_created_at' => CREATED + 30,
    'payload_json' => '{}',
    'content_hash' => hash('sha256', '8101'),
    'items_status' => 'SYNCED',
    'first_synced_at' => $now,
    'synced_at' => $now,
    'created_at' => $now,
    'updated_at' => $now,
])->execute();

// Practice material for the first store, which is what puts it in an agent's scope.
$c->createCommand()->insert('{{%order58_call_sessions}}', [
    'store_source_id' => STORE,
    'source_order_id' => 8001,
    'call_session_id' => '98765599108001',
    'created_at' => $now,
    'updated_at' => $now,
])->execute();
$sessionRow = (int) $c->getLastInsertID();
$url = 'https://recordings.invalid/aot-e2e-8001.wav';
$c->createCommand()->insert('{{%order58_call_recordings}}', [
    'session_id' => $sessionRow,
    'position' => 0,
    'url' => $url,
    'url_hash' => hash('sha256', $url),
    'created_at' => $now,
    'updated_at' => $now,
])->execute();

// The two Order58 realms, in the mirror the gates re-read on every request, and in a session each.
foreach (['agent' => AGENT_ID, 'operation' => OPERATION_ID] as $type => $id) {
    $c->createCommand()->insert('{{%order58_agents}}', [
        'admin_id' => $id,
        'username' => '__kf_e2e_aot_' . $type . '__',
        'status' => 'active',
        'user_type' => $type,
        'sync_hash' => str_repeat('0', 64),
        'synced_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ])->execute();

    $identity = [
        'admin_id' => $id,
        'username' => '__kf_e2e_aot_' . $type . '__',
        'display_name' => 'E2E ' . ucfirst($type),
        'email' => null,
        'status' => 'active',
        'user_type' => $type,
    ];
    file_put_contents($sessionDir . '/sess_' . SESSIONS[$type], 'kf.agent|' . serialize($identity));
}

echo json_encode([
    'admin' => ADMIN,
    'password' => PASSWORD,
    'store' => STORE,
    'host' => HOST,
    'phone' => PHONE,
    'ready' => 8001,
    'notReady' => 8002,
    'otherStore' => OTHER_STORE,
    'otherOrder' => 8101,
    'sessions' => SESSIONS,
], JSON_THROW_ON_ERROR) . "\n";
