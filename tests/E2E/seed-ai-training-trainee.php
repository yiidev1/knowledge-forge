<?php

declare(strict_types=1);

/**
 * Fixture for tests/E2E/ai-training-trainee.js — Order58 trainee sign-in, access and attribution.
 *
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training-trainee.php > "$KF_FIXTURES"
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training-trainee.php --cleanup
 *
 * Everything here is synthetic and scoped to fixture ids (store 987655977, Order58 accounts 987655960–
 * 987655986): one store with one ready Original Order of two items and a Case Order recording (which is what
 * puts the store in an agent's or trainee's practice scope), one administrator, and Order58 mirror rows for
 * every sign-in scenario. The printed JSON also carries the users the Order58 stand-in
 * (tests/E2E/mock-order58-auth.php) answers for, and a demo-order template the test turns into a submitted
 * Practice Order. Refuses to run against anything but a *_test database.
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

const STORE = 987655977;
const ORDER = 8301;
const DEMO_ID = 9830101;
const HOST = 'aot-trainee-e2e.order58.com';
const PHONE = '5559870177';
const CALL_SESSION = '98765597783010';
const ADMIN = '__kf_e2e_trainee_admin__';
const ADMIN_PASSWORD = 'E2ETraineeAdminPassw0rd!fixture';
const PASSWORD = 'E2E-Trainee-Fixture-Pass-1'; // the fake Order58 password every fixture account shares

// username => [admin_id, ORDER58 user_type, ORDER58 status, sign-in path, local mirror]
// `path` primary: the Integration API admits the account when active. fallback: it answers 401 and only the
// validate API (which here vouches for any right password, whatever the status) knows the password — the
// account itself is then read from the Integration API. `mirror`: omitted = the local `order58_agents` row
// matches Order58; [type, status] = the mirror disagrees with Order58; false = no mirror row at all. Sign-in
// must follow Order58 in every case.
const USERS = [
    '__kf_e2e_tr_agent__' => [987655960, 'agent', 'active', 'primary'],
    '__kf_e2e_tr_agent_disabled__' => [987655961, 'agent', 'disable', 'primary'],
    '__kf_e2e_tr_agent_inactive__' => [987655962, 'agent', 'inactive', 'primary'],
    '__kf_e2e_tr_trainee__' => [987655963, 'trainee', 'active', 'primary'],
    '__kf_e2e_tr_trainee_disabled__' => [987655964, 'trainee', 'disable', 'primary'],
    '__kf_e2e_tr_trainee_inactive__' => [987655965, 'trainee', 'inactive', 'primary'],
    '__kf_e2e_tr_operation__' => [987655966, 'operation', 'active', 'primary'],
    '__kf_e2e_tr_operation_disabled__' => [987655967, 'operation', 'disable', 'primary'],
    '__kf_e2e_tr_operation_inactive__' => [987655968, 'operation', 'inactive', 'primary'],
    '__kf_e2e_tr_fb_agent__' => [987655969, 'agent', 'active', 'fallback'],
    '__kf_e2e_tr_fb_trainee__' => [987655970, 'trainee', 'active', 'fallback'],
    '__kf_e2e_tr_fb_operation__' => [987655971, 'operation', 'active', 'fallback'],
    '__kf_e2e_tr_fb_agent_inactive__' => [987655972, 'agent', 'inactive', 'fallback'],
    '__kf_e2e_tr_fb_trainee_disabled__' => [987655973, 'trainee', 'disable', 'fallback'],
    '__kf_e2e_tr_fb_operation_disabled__' => [987655974, 'operation', 'disable', 'fallback'],
    '__kf_e2e_tr_mirror_conflict_role__' => [987655975, 'trainee', 'active', 'primary', ['agent', 'disable']],
    '__kf_e2e_tr_mirror_conflict_status__' => [987655976, 'agent', 'active', 'primary', ['agent', 'disable']],
    '__kf_e2e_tr_promoted__' => [987655977, 'trainee', 'active', 'primary'],
    '__kf_e2e_tr_revoked_agent__' => [987655978, 'agent', 'active', 'primary'],
    '__kf_e2e_tr_revoked_trainee__' => [987655979, 'trainee', 'active', 'primary'],
    '__kf_e2e_tr_revoked_operation__' => [987655980, 'operation', 'active', 'primary'],
    '__kf_e2e_tr_not_in_mirror__' => [987655981, 'trainee', 'active', 'primary', false],
    '__kf_e2e_tr_fb_not_in_mirror__' => [987655982, 'agent', 'active', 'fallback', false],
    '__kf_e2e_tr_fb_mirror_says_active__' => [987655983, 'agent', 'disable', 'fallback', ['agent', 'active']],
    '__kf_e2e_tr_fb_ambiguous__' => [987655984, 'agent', 'active', 'fallback'],
    '__kf_e2e_tr_fb_identity_down__' => [987655986, 'agent', 'active', 'fallback'],
];
// Order58 accounts beyond the users above: a disabled duplicate of a username, which makes it ambiguous.
const EXTRA_ACCOUNTS = [
    ['admin_id' => 987655985, 'username' => '__KF_E2E_TR_FB_AMBIGUOUS__', 'user_type' => 'agent', 'status' => 'disable'],
];
// A login the validate API accepts but the Integration API does not know at all.
const VALIDATE_ONLY = ['__kf_e2e_tr_fb_unknown__'];
// A login whose account search fails, as if Order58 were down.
const IDENTITY_DOWN = ['__kf_e2e_tr_fb_identity_down__'];

$ids = array_merge(array_map(static fn(array $u): int => $u[0], array_values(USERS)), array_column(EXTRA_ACCOUNTS, 'admin_id'));

// ---- cleanup first, so a re-run starts clean
// The fixture administrator's impersonation audit (user-management.js), if those tables exist yet.
if ($c->getTableSchema('{{%impersonation_sessions}}') !== null) {
    $c->createCommand()->delete('{{%impersonation_events}}', ['admin_username' => ADMIN])->execute();
    $c->createCommand()->delete('{{%impersonation_sessions}}', ['admin_username' => ADMIN])->execute();
}
$c->createCommand()->delete('{{%admin_users}}', ['username' => ADMIN])->execute();
$c->createCommand()->delete('{{%order58_agents}}', ['admin_id' => $ids])->execute();
$c->createCommand()->delete('{{%agent_login_activity}}', ['agent_admin_id' => $ids])->execute();
$c->createCommand()->delete('{{%conversations}}', ['agent_admin_id' => $ids])->execute();
$c->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => STORE])->execute();
$c->createCommand()->delete('{{%order_testing_demo_orders}}', ['store_source_id' => STORE])->execute();
$c->createCommand()->delete('{{%order_testing_attempts}}', ['store_source_id' => STORE])->execute();
$sessionRows = $c->createCommand('SELECT id FROM {{%order58_call_sessions}} WHERE store_source_id = :s', [':s' => STORE])->queryColumn();
if ($sessionRows !== []) {
    $c->createCommand()->delete('{{%order58_call_recordings}}', ['session_id' => $sessionRows])->execute();
}
$c->createCommand()->delete('{{%order58_call_sessions}}', ['store_source_id' => STORE])->execute();
$c->createCommand()->delete('{{%order58_orders}}', ['account_id' => STORE])->execute();
$c->createCommand()->delete('{{%ai_training_original_order_items}}', ['store_account_id' => STORE])->execute();
$c->createCommand()->delete('{{%ai_training_original_orders}}', ['account_id' => STORE])->execute();
$c->createCommand()->delete('{{%order58_stores}}', ['source_id' => STORE])->execute();
$keys = [hash('sha256', strtolower(ADMIN) . '|127.0.0.1')];
foreach ([...array_keys(USERS), ...VALIDATE_ONLY] as $username) {
    $keys[] = hash('sha256', strtolower('order58-agent:' . $username) . '|127.0.0.1');
}
$c->createCommand()->delete('{{%auth_login_attempts}}', ['attempt_key' => $keys])->execute();

if (in_array('--cleanup', $argv, true)) {
    echo "trainee fixture removed\n";

    return;
}

$now = gmdate('Y-m-d H:i:s');
$created = time() - 3600;

$c->createCommand()->insert('{{%admin_users}}', [
    'username' => ADMIN,
    'password_hash' => (new NativePasswordHasher())->hash(ADMIN_PASSWORD),
    'created_at' => $now,
    'updated_at' => $now,
])->execute();

$c->createCommand()->insert('{{%order58_stores}}', [
    'source_id' => STORE, 'name' => 'AOT Trainee Fixture Store', 'company' => 'KFTRN', 'host' => HOST, 'active' => 1,
    'sync_hash' => str_repeat('0', 64), 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
])->execute();

// One ready Original Order with two synthetic items.
$items = [
    ['id' => 830101, 'name' => 'E2E Fried Rice', 'qty' => 1, 'price' => '9.50', 'product' => 501],
    ['id' => 830102, 'name' => 'E2E Egg Roll', 'qty' => 2, 'price' => '2.00', 'product' => 502],
];
$rawItems = [];
$rows = [];
foreach ($items as $i => $item) {
    $data = json_encode(['product' => ['id' => $item['product'], 'name' => $item['name'], 'sn' => 'E2E-' . $item['product']], 'additionals' => [], 'combinations' => []], JSON_THROW_ON_ERROR);
    $rawItems[] = ['id' => $item['id'], 'name' => $item['name'], 'qty' => $item['qty'], 'desc' => '', 'price' => $item['price'], 'order_id' => ORDER, 'product_id' => $item['product'], 'data' => $data];
    $rows[] = [
        'store_account_id' => STORE, 'source_order_id' => ORDER, 'source_item_id' => $item['id'], 'name' => $item['name'],
        'qty' => $item['qty'], 'desc' => '', 'price' => $item['price'], 'data' => $data, 'position' => $i,
        'comparison_json' => json_encode([
            'qty' => $item['qty'], 'deleted' => false, 'matchKey' => 'p:' . $item['product'], 'productId' => $item['product'],
            'productSn' => 'E2E-' . $item['product'], 'unitPrice' => (float) $item['price'], 'additionals' => [],
            'displayName' => $item['name'], 'productName' => $item['name'], 'combinations' => [], 'instructions' => '',
        ], JSON_THROW_ON_ERROR),
        'content_hash' => hash('sha256', (string) $item['id']), 'created_at' => $now, 'updated_at' => $now,
    ];
}
$payload = ['id' => ORDER, 'type' => 'take-out', 'total_amount' => '13.50', 'account_id' => STORE, 'created_at' => $created, 'timezone' => 'America/New_York', 'data' => '{}', 'items' => $rawItems];
$c->createCommand()->insert('{{%ai_training_original_orders}}', [
    'account_id' => STORE, 'source_order_id' => ORDER, 'type' => 'take-out', 'reservation_phone' => PHONE, 'total_amount' => '13.50',
    'timezone' => 'America/New_York', 'source_created_at' => $created, 'payload_json' => json_encode($payload, JSON_THROW_ON_ERROR),
    'content_hash' => hash('sha256', 'trainee-e2e-' . ORDER), 'items_status' => 'SYNCED', 'items_count' => count($items),
    'first_synced_at' => $now, 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
])->execute();
foreach ($rows as $row) {
    $c->createCommand()->insert('{{%ai_training_original_order_items}}', $row)->execute();
}

// The order a Case Order recording belongs to, and the recording that puts the store in practice scope.
$c->createCommand()->insert('{{%order58_orders}}', [
    'account_id' => STORE, 'source_order_id' => ORDER, 'type' => 'take-out', 'reservation_phone' => PHONE, 'timezone' => 'America/New_York',
    'source_created_at' => $created, 'payload_json' => '{}', 'content_hash' => str_repeat('0', 64), 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
])->execute();
$c->createCommand()->insert('{{%order58_call_sessions}}', [
    'store_source_id' => STORE, 'source_order_id' => ORDER, 'call_session_id' => CALL_SESSION, 'created_at' => $now, 'updated_at' => $now,
])->execute();
$url = 'https://recordings.invalid/aot-trainee-e2e-' . ORDER . '.wav';
$c->createCommand()->insert('{{%order58_call_recordings}}', [
    'session_id' => (int) $c->getLastInsertID(), 'position' => 0, 'url' => $url, 'url_hash' => hash('sha256', $url), 'created_at' => $now, 'updated_at' => $now,
])->execute();

// The local Order58 mirror — which sign-in never reads. Where a fixture says so it disagrees with Order58, or
// has no row at all; the Practice Orders and Order Testing gates still read it, as they always have.
$mock = [];
foreach (USERS as $username => $u) {
    $mirror = $u[4] ?? [$u[1], $u[2]];
    if ($mirror !== false) {
        $c->createCommand()->insert('{{%order58_agents}}', [
            'admin_id' => $u[0], 'username' => $username, 'first_name' => 'E2E', 'last_name' => ucfirst($mirror[0]),
            'status' => $mirror[1], 'user_type' => $mirror[0], 'sync_hash' => str_repeat('0', 64), 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }
    $mock[$username] = ['admin_id' => $u[0], 'user_type' => $u[1], 'status' => $u[2], 'path' => $u[3]];
}

echo json_encode([
    'admin' => ADMIN,
    'adminPassword' => ADMIN_PASSWORD,
    'store' => STORE,
    'order' => ORDER,
    'demoId' => DEMO_ID,
    'mock' => ['password' => PASSWORD, 'users' => $mock, 'extra_accounts' => EXTRA_ACCOUNTS, 'validate_only' => VALIDATE_ONLY, 'identity_down' => IDENTITY_DOWN],
    'demoTemplate' => $payload,
], JSON_THROW_ON_ERROR) . "\n";
