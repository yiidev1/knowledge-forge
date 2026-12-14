<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Auth\Infrastructure\DbAdminUserRepository;
use App\Auth\Infrastructure\NativePasswordHasher;
use App\Shared\Domain\Clock\SystemClock;
use App\Tests\Support\IntegrationDb;
use App\Tests\Support\WebTester;
use PHPUnit\Framework\Assert;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

use function bin2hex;
use function gmdate;
use function hash;
use function json_decode;
use function random_bytes;
use function str_repeat;

/**
 * AI Order Training (Phase 1), through the real application.
 *
 * **No request leaves the machine.** Nothing here presses a step, a Case Order sync or anything else
 * that would ask Order58: starting an Original Order sync only writes a PENDING job, and the step that
 * would call the provider is covered against a scripted client in the integration suite.
 *
 * Signed in as an administrator, the one realm this suite can sign into without Order58. Operation and
 * agent placement is asserted from the route table (AiTrainingRouteTableTest) and the request service's
 * own actor check (OriginalOrderSyncTest).
 */
final class AiTrainingCest
{
    private const ADMIN = '__kf_ai_training_admin__';
    private const PASSWORD = 'AiTrainingPassw0rd!secure';

    private const STORE = 987655981;
    private const STORE_NAME = 'AOT Web Fixture Store';
    private const HOST = 'aot-web.order58.com';
    private const READY = 7001;
    private const NOT_READY = 7002;
    private const PHONE = '5559870001';
    private const PAYLOAD_MARKER = 'KF_AOT_PAYLOAD_MARKER';

    /** Noon, 2100-01-01, New York: newer than anything else on the database, so these rows lead the list. */
    private const CREATED = 4102506000;

    private ConnectionInterface $connection;

    public function _before(WebTester $I): void
    {
        $this->connection = IntegrationDb::connectOrSkip();
        $this->cleanup();

        (new DbAdminUserRepository($this->connection, new SystemClock()))
            ->create(self::ADMIN, (new NativePasswordHasher())->hash(self::PASSWORD));

        $this->seed();
    }

    public function _after(WebTester $I): void
    {
        $this->cleanup();
    }

    // ------------------------------------------------------------------ access

    public function aGuestIsSentToSignIn(WebTester $I): void
    {
        $I->amOnPage('/ai-training');
        $I->seeCurrentUrlEquals('/login');

        $I->amOnPage('/agent/ai-training');
        $I->seeCurrentUrlEquals('/login');
    }

    /** The agent mount is behind the agent gate: an administrator session does not open it. */
    public function anAdministratorCannotUseTheAgentMount(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/agent/ai-training');

        $I->seeCurrentUrlEquals('/');
    }

    public function theSidebarLinksThePage(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/');

        $I->seeLink('AI Order Training', '/ai-training');
    }

    // ------------------------------------------------------------------ the listing

    public function theListingShowsOriginalOrdersByDefault(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training');

        $I->seeResponseCodeIs(200);
        $I->see('AI Order Training', 'h1');
        $I->see('Sync Order58 Original Orders');
        $I->see('Sync Order58 Case Orders');
        $I->see('Sync Demo Orders');
        foreach (['Order', 'Store', 'Type', 'Total Amount', 'Training', 'Results'] as $heading) {
            $I->see($heading, 'th');
        }
        // No Order Date, Practice Status or Practice Order column, and no Score / Call Time on the staff mount.
        $I->dontSee('Order Date', 'th');
        $I->dontSee('Practice Status', 'th');
        $I->dontSee('Practice Order', 'th');
        $I->dontSee('Score', 'th');
        $I->dontSee('Call Time', 'th');
        $I->seeNumberOfElements('.aot-table thead th', 6);
        // Total Amount: the original order's own total as Order58 recorded it, two decimals; none recorded: a dash.
        $I->see('$1,234.57', '//tr[.//form[@action="/ai-training/order/original/' . self::STORE . '/' . self::READY . '/train"]]//*[@data-aot-total]');
        $I->see('—', '//tr[.//*[@data-aot-not-ready]]//*[@data-aot-total]');

        $I->see('#' . self::READY);
        $I->see('#' . self::NOT_READY);
        $I->see(self::STORE_NAME);
        $I->see('Pickup');
        // Readiness still decides: a not-ready order shows a compact "Not ready" chip whose reason is one hover away.
        $I->seeElement('[data-aot-not-ready][title="Phone unavailable"]');
        $I->see('Not ready', '[data-aot-not-ready]');
        $I->dontSeeElement('form[data-aot-practice]');
        $I->seeElement('form[action="/ai-training/order/original/' . self::STORE . '/' . self::READY . '/train"]');
        // A not-ready order cannot be started.
        $I->dontSeeElement('form[action="/ai-training/order/original/' . self::STORE . '/' . self::NOT_READY . '/train"]');
        $I->seeOptionIsSelected('#aot-filter-source', 'Original Orders');
    }

    /** No raw record and no customer detail reaches the list. */
    public function theListingShowsNoRawDataOrCustomerDetails(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training?source=all');

        $I->dontSee(self::PAYLOAD_MARKER);
        $I->dontSeeInSource(self::PAYLOAD_MARKER);
        $I->dontSee(self::PHONE);
    }

    /** All sources still lists every order once; the Order No. column shows only the number. */
    public function allSourcesListEveryOrderByNumberOnly(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training?source=all&store=' . self::STORE);

        $I->see('#' . self::READY);
        $I->see('#7003');
        $I->dontSeeElement('.aot-source');
        $I->dontSee('Original + Case');
    }

    /** The order's month and day, in its own timezone, under the number: no year, time or timezone. */
    public function theOrderDateSitsUnderTheNumber(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training?store=' . self::STORE);

        $I->see('Jan 1', 'td.aot-strong .aot-order-date');
        $I->dontSee('2100', '.aot-table');
        $I->dontSee('12:00', '.aot-table');
        $I->dontSee('EST', '.aot-order-date');
    }

    public function filtersNarrowTheList(WebTester $I): void
    {
        $this->signIn($I);

        $I->amOnPage('/ai-training?order=' . self::READY);
        $I->see('#' . self::READY);
        $I->dontSee('#' . self::NOT_READY);

        $I->amOnPage('/ai-training?type=delivery&store=' . self::STORE);
        $I->see('#' . self::NOT_READY);
        $I->dontSee('#' . self::READY);

        $I->amOnPage('/ai-training?store=' . self::STORE . '&date_from=2099-12-30&date_to=2099-12-31');
        $I->see('No orders match these filters');

        $I->amOnPage('/ai-training?store=' . self::STORE . '&date_from=2100-01-01&date_to=2100-01-01');
        $I->see('#' . self::READY);

        $I->amOnPage('/ai-training?per_page=50');
        $I->seeOptionIsSelected('#aot-filter-size', '50');
    }

    /** The administrators' Attempts filter: whether anybody trained on the order, exactly as the Results column counts. */
    public function theAttemptsFilterAgreesWithTheResultsColumn(WebTester $I): void
    {
        $this->seedAttempt(self::READY, 'COMPLETED', true);
        $this->seedAttempt(self::READY, 'AWAITING', true);
        // Opened and never called: a draft is no attempt.
        $this->seedAttempt(self::NOT_READY, 'OPEN', false);
        $this->signIn($I);
        $list = '/ai-training?store=' . self::STORE;

        foreach (['any' => self::READY, 'results' => self::READY, 'none' => self::NOT_READY] as $filter => $shown) {
            $I->amOnPage($list . '&attempts=' . $filter);
            $I->seeOptionIsSelected('#aot-filter-attempts', $filter === 'any' ? 'With attempts' : ($filter === 'results' ? 'With results' : 'No attempts yet'));
            $I->see('#' . $shown, '.aot-table');
            $I->dontSee('#' . ($shown === self::READY ? self::NOT_READY : self::READY), '.aot-table');
            $I->see('Showing 1–1 of 1 original orders');
        }

        $I->amOnPage($list . '&attempts=results');
        $I->see('View Results (1)', '[data-aot-results]');
        $I->amOnPage($list . '&attempts=any&type=delivery');
        $I->see('No orders match these filters');
        $I->seeLink('Show all orders', '/ai-training');
        // Anything else is no filter.
        $I->amOnPage($list . '&attempts=many');
        $I->see('#' . self::READY, '.aot-table');
        $I->see('#' . self::NOT_READY, '.aot-table');
    }

    /** The page reads local tables only, so a malformed filter is ignored rather than failing. */
    public function malformedFiltersAreIgnored(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training?store=1%20OR%201=1&page=-3&per_page=9999&source=x&date_from=2026-02-31');

        $I->seeResponseCodeIs(200);
        $I->see('#' . self::READY);
    }

    public function theSyncDialogCarriesTheConfiguredLimit(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training');

        // Order58 answers at most 6 inclusive dates (7 are refused with HTTP 400 since 2026-12-08).
        $I->seeElement('dialog#aot-sync-dialog[data-aot-max-dates="6"]');
        $I->seeElement('#aot-sync-store option[value="' . self::STORE . '"]');
        $I->seeElement('form[action="/order-testing/sync-demo-orders"] input[name="return"][value="ai-training"]');
    }

    // ------------------------------------------------------------------ preparation and practice

    public function thePreparationPageShowsTheOrderButNotItsDetails(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training/order/original/' . self::STORE . '/' . self::READY);

        $I->seeResponseCodeIs(200);
        $I->see('Start Training', 'h1');
        $I->see(self::STORE_NAME);
        $I->see('#' . self::READY);
        $I->see('Pickup');
        $I->see('Ready', '.badge--success');
        $I->see('Open Practice Order');
        $I->seeLink('Back to AI Order Training', '/ai-training');
        $I->dontSee(self::PHONE);
        $I->dontSeeInSource(self::PAYLOAD_MARKER);
        $I->seeElement('form[data-aot-practice][target="_blank"]');

        // Opening the page started nothing.
        Assert::assertSame(0, $this->attempts());
    }

    public function anUnknownOrderIsNotFound(WebTester $I): void
    {
        $this->signIn($I);

        $I->amOnPage('/ai-training/order/original/' . self::STORE . '/999999');
        $I->seeResponseCodeIs(404);

        $I->amOnPage('/ai-training/order/case/' . self::STORE . '/' . self::NOT_READY);
        $I->seeResponseCodeIs(404);

        $I->amOnPage('/ai-training/order/all/' . self::STORE . '/' . self::READY);
        $I->seeResponseCodeIs(404);
    }

    /** Without script the form still works: the new tab shows the link, and the attempt is recorded. */
    public function openPracticeOrderWithoutScript(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training/order/original/' . self::STORE . '/' . self::READY);

        $I->submitForm('form[data-aot-practice]', []);

        $I->see('Practice Order is ready');
        $I->seeElement('a[href="https://' . self::HOST . '/admin/demo/order/make/' . self::READY . '-' . self::PHONE . '"][rel="noopener noreferrer"]');
        Assert::assertSame(1, $this->attempts());
    }

    public function openPracticeOrderAnswersJsonForTheScript(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training/order/original/' . self::STORE . '/' . self::READY);
        $token = $I->grabValueFrom('form[data-aot-practice] input[name="_csrf"]');

        $I->haveHttpHeader('Accept', 'application/json');
        $I->sendAjaxPostRequest('/ai-training/order/original/' . self::STORE . '/' . self::READY . '/practice', ['_csrf' => $token]);

        $I->seeResponseCodeIs(200);
        $answer = json_decode($I->grabPageSource(), true);
        Assert::assertSame('https://' . self::HOST . '/admin/demo/order/make/' . self::READY . '-' . self::PHONE, $answer['url'] ?? null);

        // A not-ready order is refused with its reason, and nothing is recorded for it.
        $I->sendAjaxPostRequest('/ai-training/order/original/' . self::STORE . '/' . self::NOT_READY . '/practice', ['_csrf' => $token]);
        $I->seeResponseCodeIs(422);
        Assert::assertStringContainsString('Phone unavailable', (string) (json_decode($I->grabPageSource(), true)['error'] ?? ''));
        Assert::assertSame(1, $this->attempts());
    }

    public function openPracticeOrderRequiresCsrf(WebTester $I): void
    {
        $this->signIn($I);
        $I->haveHttpHeader('Accept', 'application/json');
        $I->sendAjaxPostRequest('/ai-training/order/original/' . self::STORE . '/' . self::READY . '/practice', []);

        $I->dontSeeResponseCodeIs(200);
        Assert::assertSame(0, $this->attempts());
    }

    // ------------------------------------------------------------------ starting a sync (no provider call)

    public function aSyncRequestIsValidatedOnTheServer(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training');
        $token = $I->grabValueFrom('form[action="/order-testing/sync-demo-orders"] input[name="_csrf"]');
        $I->haveHttpHeader('Accept', 'application/json');

        $I->sendAjaxPostRequest('/ai-training/sync', ['_csrf' => $token, 'store' => (string) self::STORE, 'date_from' => '2026-11-01', 'date_to' => '2026-11-07']);
        $I->seeResponseCodeIs(422);
        Assert::assertArrayHasKey('dates', json_decode($I->grabPageSource(), true)['errors'] ?? []);

        $I->sendAjaxPostRequest('/ai-training/sync', ['_csrf' => $token, 'store' => '987655999', 'date_from' => '2026-11-01', 'date_to' => '2026-11-01']);
        $I->seeResponseCodeIs(422);
        Assert::assertArrayHasKey('store', json_decode($I->grabPageSource(), true)['errors'] ?? []);

        Assert::assertSame(0, $this->jobs());
    }

    /**
     * Starting writes a PENDING sync and nothing else; a second press joins it.
     *
     * The `run` POST — the one that would ask Order58 — is never sent from this suite: the served
     * application holds the real credential. The run itself is covered against a scripted client.
     */
    public function aSyncRequestCreatesOneJobPerStore(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training');
        $token = $I->grabValueFrom('form[action="/order-testing/sync-demo-orders"] input[name="_csrf"]');
        $I->haveHttpHeader('Accept', 'application/json');

        $I->sendAjaxPostRequest('/ai-training/sync', ['_csrf' => $token, 'store' => (string) self::STORE, 'date_from' => '2026-11-01', 'date_to' => '2026-11-06']);
        $I->seeResponseCodeIs(200);
        $first = json_decode($I->grabPageSource(), true);
        Assert::assertFalse($first['joined']);
        Assert::assertSame('PENDING', $first['job']['status']);
        Assert::assertSame(self::STORE, $first['job']['store']);

        $I->sendAjaxPostRequest('/ai-training/sync', ['_csrf' => $token, 'store' => (string) self::STORE, 'date_from' => '2026-11-02', 'date_to' => '2026-11-02']);
        $second = json_decode($I->grabPageSource(), true);
        Assert::assertTrue($second['joined']);
        Assert::assertSame($first['job']['id'], $second['job']['id']);
        Assert::assertSame(1, $this->jobs());

        // The status endpoint reads the job; it carries no token and no raw answer.
        $I->sendAjaxGetRequest('/ai-training/sync/' . $first['job']['id']);
        $I->seeResponseCodeIs(200);
        $status = json_decode($I->grabPageSource(), true);
        Assert::assertSame($first['job']['id'], $status['job']['id'] ?? null);

        // Coming back, the page itself shows nothing of it — the dialog is told, so it can follow the
        // sync again instead of starting a second.
        $I->amOnPage('/ai-training');
        $I->dontSee('Latest Original Order synchronisation');
        $I->dontSeeElement('.aot-filters ~ .aot-job, [data-aot-panel]');
        $active = json_decode((string) $I->grabAttributeFrom('dialog#aot-sync-dialog', 'data-aot-active'), true);
        Assert::assertContains(['id' => $first['job']['id'], 'store' => self::STORE], $active);
    }

    public function aSyncRequestRequiresCsrf(WebTester $I): void
    {
        $this->signIn($I);
        $I->haveHttpHeader('Accept', 'application/json');
        $I->sendAjaxPostRequest('/ai-training/sync', ['store' => (string) self::STORE, 'date_from' => '2026-11-01', 'date_to' => '2026-11-01']);

        $I->dontSeeResponseCodeIs(200);
        Assert::assertSame(0, $this->jobs());
    }

    // ------------------------------------------------------------------ the reused syncs

    /** The Case Order status is mounted for staff here; it reads and never asks the provider. */
    public function theCaseOrderStatusIsReachableFromThisModule(WebTester $I): void
    {
        $this->signIn($I);
        $I->sendAjaxGetRequest('/ai-training/case-orders/status');

        $I->seeResponseCodeIs(200);
        Assert::assertTrue(json_decode($I->grabPageSource(), true)['success'] ?? false);
    }

    /** The existing demo import, returning here. The local directory may be missing; that is handled. */
    public function syncDemoOrdersReturnsHere(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training');

        $I->submitForm('form[action="/order-testing/sync-demo-orders"]', []);

        $I->seeCurrentUrlEquals('/ai-training');
        $I->see('AI Order Training', 'h1');
    }

    // ------------------------------------------------------------------ Setting AI Tool

    /** The dialog opens on the saved choice (OpenAI by default) and shows each provider's configured model. */
    public function theSettingAiToolDialogShowsTheSavedProvider(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training');

        $I->see('Setting AI Tool', 'button[data-aot-provider-open]');
        $I->see('AI Tool Settings', '#aot-provider-dialog h2');
        $I->see('Select AI Provider', '#aot-provider-dialog label[for="aot-provider-select"]');
        $I->seeOptionIsSelected('#aot-provider-select', 'OpenAI');
        // Gemini has no key on this test server: offered, marked, never saved (see below).
        $I->see('Google Gemini (not configured)', '#aot-provider-select option[value="gemini"]');
        $I->seeElement('#aot-provider-select option[value="openai"][data-configured="1"]');
        $I->seeElement('#aot-provider-select option[value="gemini"][data-configured="0"][data-model="gemini-4-live"]');
        $I->seeElement('#aot-provider-dialog [data-aot-provider-model]');
        $I->seeElement('#aot-provider-dialog button[type="submit"][data-busy-label]');
        $I->see('Cancel', '#aot-provider-dialog button[data-practice-dialog-close]');
        $I->see('OpenAI', '[data-aot-provider-current] strong');
        // Names only: no key and no key setting value is ever printed.
        $I->dontSeeInSource('sk-');
        $I->dontSeeInSource('GEMINI_API_KEY=');
    }

    public function aProviderNotConfiguredHereCannotBeSaved(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training');

        $I->submitForm('form[data-aot-provider-form]', ['ai_provider' => 'gemini']);

        $I->seeCurrentUrlEquals('/ai-training');
        $I->see('Google Gemini is not configured on this server yet');
        $I->seeOptionIsSelected('#aot-provider-select', 'OpenAI');
        Assert::assertNull($this->preference());
    }

    public function anUnknownProviderIsRefusedAndNothingIsSaved(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training');
        $token = $I->grabValueFrom('form[data-aot-provider-form] input[name="_csrf"]');

        // The redirect back is followed: the answer is the listing, with the refusal.
        $I->sendAjaxPostRequest('/ai-training/settings', ['_csrf' => $token, 'ai_provider' => 'anthropic']);

        $I->see('That is not an AI provider this server knows about');
        Assert::assertNull($this->preference());
    }

    public function theChoiceIsSavedForThisPersonAndShownAfterAReload(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training');

        $I->submitForm('form[data-aot-provider-form]', ['ai_provider' => 'openai']);

        $I->seeCurrentUrlEquals('/ai-training');
        $I->see('AI provider saved: OpenAI');
        Assert::assertSame('openai', $this->preference());
        $I->amOnPage('/ai-training');
        $I->seeOptionIsSelected('#aot-provider-select', 'OpenAI');
    }

    public function savingTheChoiceRequiresCsrf(WebTester $I): void
    {
        $this->signIn($I);
        $I->sendAjaxPostRequest('/ai-training/settings', ['ai_provider' => 'openai']);

        $I->dontSeeResponseCodeIs(200);
        Assert::assertNull($this->preference());
    }

    // ------------------------------------------------------------------ harness

    /** The test administrator's saved AI provider, or null. */
    private function preference(): ?string
    {
        $id = (new Query($this->connection))->select('id')->from('{{%admin_users}}')->where(['username' => self::ADMIN])->scalar();
        $value = (new Query($this->connection))->select('ai_provider')->from('{{%ai_training_preferences}}')
            ->where(['actor_type' => 'ADMIN', 'actor_id' => $id])->scalar();

        return $value === false || $value === null ? null : (string) $value;
    }

    private function signIn(WebTester $I): void
    {
        $I->amOnPage('/login');
        $I->submitForm('form', ['username' => self::ADMIN, 'password' => self::PASSWORD]);
    }

    private function attempts(): int
    {
        return (int) (new Query($this->connection))->from('{{%order_testing_attempts}}')
            ->where(['store_source_id' => self::STORE])->count();
    }

    private function jobs(): int
    {
        return (int) (new Query($this->connection))->from('{{%ai_training_sync_jobs}}')
            ->where(['account_id' => self::STORE])->count();
    }

    private function seed(): void
    {
        $now = gmdate('Y-m-d H:i:s');

        $this->connection->createCommand()->insert('{{%order58_stores}}', [
            'source_id' => self::STORE,
            'name' => self::STORE_NAME,
            'company' => 'KFAOT',
            'host' => self::HOST,
            'active' => 1,
            'sync_hash' => str_repeat('0', 64),
            'synced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        foreach ([
            [self::READY, 'take-out', self::PHONE, self::CREATED + 20, '1234.56700'],
            [self::NOT_READY, 'delivery', null, self::CREATED + 10, null],
        ] as [$order, $type, $phone, $created, $total]) {
            $this->connection->createCommand()->insert('{{%ai_training_original_orders}}', [
                'account_id' => self::STORE,
                'source_order_id' => $order,
                'total_amount' => $total,
                'type' => $type,
                'reservation_phone' => $phone,
                'timezone' => 'America/New_York',
                'source_created_at' => $created,
                'payload_json' => '{"note":"' . self::PAYLOAD_MARKER . '"}',
                'content_hash' => hash('sha256', (string) $order),
                'items_status' => 'SYNCED',
                'items_count' => 1,
                'first_synced_at' => $now,
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        // A Case Order that is also an Original Order, and one that is only a Case Order.
        foreach ([[self::READY, self::CREATED + 20], [7003, self::CREATED]] as [$order, $created]) {
            $this->connection->createCommand()->insert('{{%order58_orders}}', [
                'account_id' => self::STORE,
                'source_order_id' => $order,
                'type' => 'take-out',
                'reservation_phone' => self::PHONE,
                'timezone' => 'America/New_York',
                'source_created_at' => $created,
                'payload_json' => '{"note":"' . self::PAYLOAD_MARKER . '"}',
                'content_hash' => str_repeat('0', 64),
                'synced_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
    }

    private function seedAttempt(int $order, string $status, bool $called): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->connection->createCommand()->insert('{{%ai_training_attempts}}', [
            'public_id' => bin2hex(random_bytes(16)), 'source' => 'original', 'account_id' => self::STORE, 'source_order_id' => $order,
            'actor_type' => 'TRAINEE', 'actor_id' => 987655982, 'actor_name' => 'AOT Trainee', 'status' => $status,
            'call_status' => $called ? 'ENDED' : 'NOT_STARTED', 'call_started_at' => $called ? $now : null,
            'expected_json' => '{}', 'scenario_json' => '{}', 'state_json' => '{}', 'transcript_json' => '[]', 'created_at' => $now, 'updated_at' => $now,
        ])->execute();
    }

    /** Scoped to this suite's own fixtures, never a blanket delete. */
    private function cleanup(): void
    {
        $adminIds = (new Query($this->connection))
            ->select('id')->from('{{%admin_users}}')->where(['username' => self::ADMIN])->column();

        if ($adminIds !== []) {
            $this->connection->createCommand()->delete('{{%ai_training_preferences}}', ['actor_type' => 'ADMIN', 'actor_id' => $adminIds])->execute();
            $this->connection->createCommand()->delete('{{%admin_users}}', ['id' => $adminIds])->execute();
        }

        $this->connection->createCommand()->delete('{{%order_testing_attempts}}', ['store_source_id' => self::STORE])->execute();
        $this->connection->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => self::STORE])->execute();
        $this->connection->createCommand()->delete('{{%ai_training_sync_jobs}}', ['account_id' => self::STORE])->execute();
        $this->connection->createCommand()->delete('{{%ai_training_original_orders}}', ['account_id' => self::STORE])->execute();
        $this->connection->createCommand()->delete('{{%order58_orders}}', ['account_id' => self::STORE])->execute();
        $this->connection->createCommand()->delete('{{%order58_stores}}', ['source_id' => self::STORE])->execute();
    }
}
