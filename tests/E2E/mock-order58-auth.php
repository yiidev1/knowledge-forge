<?php

declare(strict_types=1);

/*
 * A local stand-in for the two Order58 sign-in APIs, for tests/E2E/ai-training-trainee.js only.
 *
 *   KF_MOCK_USERS=/path/users.json php -S 127.0.0.1:8099 tests/E2E/mock-order58-auth.php
 *
 * It answers exactly as the real APIs do (shapes taken from the Order58 Integration API, api/integration/v1,
 * and from App\Order58\Client\HttpOrder58CredentialValidator), for FAKE fixture users the test writes to
 * KF_MOCK_USERS — nothing real is accepted, stored or logged:
 *
 *  - POST /authenticate {username, password} (Integration API, primary)
 *      200 {success: true, data: {authenticated: true, user: {...}}, meta: {}} for an account whose `path` is
 *          "primary", password right, status active. The fixture users carry ORDER58's values; the local
 *          `order58_agents` mirror is seeded separately and may disagree, which is the point of some cases.
 *      401 {success: false, error: {code: INVALID_CREDENTIALS}} for everything else — unknown user, wrong
 *          password, a blocked account — one answer for all, exactly like the real endpoint.
 *      401 {error: {code: UNAUTHORIZED}} when the Bearer token is not the test's dummy token, so a run that
 *          accidentally sent a real token fails loudly instead of passing.
 *  - POST /validate {login, password} (fallback validate API)
 *      200 {status: 200} whenever the password is right — DELIBERATELY whatever the account's status, the
 *          worst case — so the test proves Knowledge Forge refuses disabled and inactive accounts on the
 *          fallback path from Order58's own account record. Also for the fixture's `validate_only` logins,
 *          which the Integration API does not know. 400 {status: 400} otherwise.
 *  - GET /agents?search=&per_page= (Integration API account search) and GET /agents/{admin_id}
 *      The accounts are the fixture users (their Order58 values) plus `extra_accounts` (e.g. a disabled
 *      duplicate of a username). Same envelope as the real API — {success, data, pagination, meta} — with
 *      every agent field the real API sends; 404 NOT_FOUND for an unknown id; 500 for a search touching a
 *      login listed in `identity_down`, or a lookup of that login's id, to play an Order58 outage. Without a
 *      search term it is the paginated agents list the Agents sync reads (`agents_list_delay_ms` slows it,
 *      `agents_list_error: true` → 400).
 */

const DUMMY_TOKEN = 'Bearer e2e-dummy-token';

header('Content-Type: application/json');

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];
$file = (string) getenv('KF_MOCK_USERS');
$fixture = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
$users = is_array($fixture) ? ($fixture['users'] ?? []) : [];
$password = is_array($fixture) ? (string) ($fixture['password'] ?? '') : '';

if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== DUMMY_TOKEN || $password === '') {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => ['code' => 'UNAUTHORIZED', 'message' => 'Authentication is required.']]);

    return;
}

if ($path === '/authenticate') {
    $user = $users[(string) ($body['username'] ?? '')] ?? null;
    $type = is_array($user) ? (string) $user['user_type'] : '';
    $status = is_array($user) ? (string) $user['status'] : '';

    if (is_array($user) && $user['path'] === 'primary' && ($body['password'] ?? null) === $password && $status === 'active') {
        echo json_encode(['success' => true, 'data' => ['authenticated' => true, 'user' => [
            'admin_id' => $user['admin_id'],
            'username' => (string) $body['username'],
            'first_name' => 'E2E',
            'last_name' => ucfirst($type),
            'email_address' => null,
            'contact_number' => null,
            'role' => null,
            'status' => $status,
            'user_type' => $type,
            'id_user_uniq' => null,
            'account_id' => 2,
            'account_ids' => [2],
        ]], 'meta' => []]);

        return;
    }

    http_response_code(401);
    echo json_encode(['success' => false, 'error' => ['code' => 'INVALID_CREDENTIALS', 'message' => 'Invalid username or password.']]);

    return;
}

$accounts = [];
foreach ($users as $name => $u) {
    $accounts[] = ['admin_id' => $u['admin_id'], 'username' => $name, 'user_type' => $u['user_type'], 'status' => $u['status']];
}
foreach (is_array($fixture) ? ($fixture['extra_accounts'] ?? []) : [] as $extra) {
    $accounts[] = $extra;
}
$record = static fn(array $a): array => [
    'admin_id' => $a['admin_id'], 'username' => $a['username'], 'first_name' => 'E2E', 'last_name' => ucfirst((string) $a['user_type']),
    'email_address' => null, 'contact_number' => null, 'role' => '1', 'status' => $a['status'], 'user_type' => $a['user_type'],
    'id_user_uniq' => null, 'account_id' => 21, 'main_account' => null, 'show_user' => 1, 'live_agent_status' => 0, 'online' => 0,
    'last_login' => null, 'date_created' => null, 'date_modified' => null, '_sync_hash' => hash('sha256', (string) json_encode($a)),
];

if ($path === '/agents' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $term = mb_strtolower((string) ($_GET['search'] ?? ''));
    // The agents LIST (no search term — what the Agents sync reads): optionally slow, to watch a sync in
    // progress, or refused, to play a sync that fails.
    if ($term === '' && is_array($fixture) && is_int($fixture['agents_list_delay_ms'] ?? null)) {
        usleep(1000 * $fixture['agents_list_delay_ms']);
    }
    if ($term === '' && is_array($fixture) && ($fixture['agents_list_error'] ?? false) === true) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => ['code' => 'BAD_REQUEST', 'message' => 'Bad request.']]);

        return;
    }
    foreach (is_array($fixture) ? ($fixture['identity_down'] ?? []) : [] as $down) {
        if ($term !== '' && str_contains(mb_strtolower((string) $down), $term)) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => ['code' => 'SERVER_ERROR', 'message' => 'Internal error.']]);

            return;
        }
    }
    $rows = [];
    foreach ($accounts as $a) {
        if ($term === '' || str_contains(mb_strtolower((string) $a['username']), $term)) {
            $rows[] = $record($a);
        }
    }
    $perPage = max(1, (int) ($_GET['per_page'] ?? 50));
    echo json_encode(['success' => true, 'data' => array_slice($rows, 0, $perPage), 'pagination' => [
        'page' => 1, 'per_page' => $perPage, 'total' => count($rows), 'total_pages' => max(1, (int) ceil(count($rows) / $perPage)),
    ], 'meta' => []]);

    return;
}

if (preg_match('#^/agents/(\d+)$#', $path, $m) === 1 && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    foreach ($accounts as $a) {
        if ((int) $a['admin_id'] === (int) $m[1]) {
            // The same outage for the account lookup, for a login listed in `identity_down`.
            if (in_array((string) $a['username'], is_array($fixture) ? ($fixture['identity_down'] ?? []) : [], true)) {
                http_response_code(500);
                echo json_encode(['success' => false, 'error' => ['code' => 'SERVER_ERROR', 'message' => 'Internal error.']]);

                return;
            }

            echo json_encode(['success' => true, 'data' => $record($a), 'meta' => []]);

            return;
        }
    }
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => 'No agent exists with that admin id.']]);

    return;
}

if ($path === '/validate') {
    $login = (string) ($body['login'] ?? '');
    $validateOnly = is_array($fixture) ? ($fixture['validate_only'] ?? []) : [];
    if ((isset($users[$login]) || in_array($login, $validateOnly, true)) && ($body['password'] ?? null) === $password) {
        echo json_encode(['status' => 200, 'name' => 'SUCCESS', 'message' => 'SUCCESS', 'code' => 1, 'account_id' => 2]);

        return;
    }

    http_response_code(400);
    echo json_encode(['name' => 'Bad Request', 'message' => 'Bad Request', 'code' => 0, 'status' => 400]);

    return;
}

http_response_code(404);
echo '{}';
