<?php

declare(strict_types=1);

namespace App\Tests\Web;

use App\Auth\Infrastructure\DbAdminUserRepository;
use App\Auth\Infrastructure\NativePasswordHasher;
use App\Shared\Domain\Clock\SystemClock;
use App\Tests\Support\IntegrationDb;
use App\Tests\Support\TrainingReportsFixture as F;
use App\Tests\Support\WebTester;
use PHPUnit\Framework\Assert;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

/**
 * AI Training Reports in the browser's terms: an administrator reaches the four reports and their exports from the
 * sidebar and the AI Order Training page; the figures on the page are the fixture's; the approved defaults hold (5
 * completed attempts for a band, administrators and Login as User attempts left out); the two hidden reports answer
 * 404; a guest is sent to sign in.
 */
final class TrainingReportsCest
{
    private const ADMIN = '__kf_training_reports_admin__';
    private const PASSWORD = 'TrainingReportsPassw0rd!secure';
    private const PERIOD = '?from=' . F::FROM . '&to=' . F::TO;

    private ConnectionInterface $connection;
    private F $fixture;

    public function _before(WebTester $I): void
    {
        $this->connection = IntegrationDb::connectOrSkip();
        $this->cleanup();
        (new DbAdminUserRepository($this->connection, new SystemClock()))
            ->create(self::ADMIN, (new NativePasswordHasher())->hash(self::PASSWORD));
        $this->fixture = new F($this->connection);
        $this->fixture->seed();
    }

    public function _after(WebTester $I): void
    {
        $this->fixture->cleanup();
        $this->cleanup();
    }

    public function aGuestIsSentToSignIn(WebTester $I): void
    {
        foreach (['', '/trainees', '/stores', '/attempts', '/mistakes', '/providers', '/trainee/person/1', '/store/1', '/attempts?export=csv'] as $path) {
            $I->amOnPage('/admin/ai-training-reports' . $path);
            $I->seeCurrentUrlEquals('/login');
        }
    }

    public function theSidebarAndTheTrainingPageLinkTheReports(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/');
        $I->seeLink('AI Training Reports', '/admin/ai-training-reports');

        $I->amOnPage('/ai-training');
        $I->seeElement('[data-aot-reports]');
        $I->seeLink('View Training Reports', '/admin/ai-training-reports');
    }

    public function onlyTheFourReportsAreOffered(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/admin/ai-training-reports' . self::PERIOD);

        foreach (['overview', 'trainees', 'stores', 'attempts'] as $tab) {
            $I->seeElement('[data-trp-tab="' . $tab . '"]');
        }
        $I->dontSeeElement('[data-trp-tab="mistakes"]');
        $I->dontSeeElement('[data-trp-tab="providers"]');
        $I->dontSee('Mistake Analysis');
        $I->dontSee('AI Provider Performance');

        foreach (['/mistakes', '/providers', '/mistakes?export=csv', '/providers?export=csv'] as $path) {
            $I->amOnPage('/admin/ai-training-reports' . $path);
            $I->seeResponseCodeIs(404);
        }

        // The order-difference filter belongs to the hidden report: ignored, and never shown.
        $I->amOnPage('/admin/ai-training-reports/attempts' . self::PERIOD . '&mistake=missing_products');
        $I->see('7 attempts');
        $I->dontSeeElement('[data-trp-chip="mistake"]');
    }

    public function theOverviewShowsTheManagementFigures(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/admin/ai-training-reports' . self::PERIOD);

        $I->seeResponseCodeIs(200);
        $I->see('AI Training Reports', 'h1');
        foreach (['Registered trainees', 'Active trainees', 'Training attempts', 'Completed', 'Incomplete', 'Average score', 'Average call time', 'Total call time'] as $card) {
            $I->see($card, '[data-trp-kpis]');
        }
        foreach (['Serious mistakes', 'Perfect', 'Pass rate', 'Not defined'] as $hidden) {
            $I->dontSee($hidden, '[data-trp-kpis]');
        }
        $I->see('7', '[data-trp-kpis]');
        $I->see('60%', '[data-trp-kpis]');
        $I->see('00:08:35', '[data-trp-kpis]');
        $I->see('00:01:58', '[data-trp-kpis]');
        $I->dontSee(' min', '[data-trp-kpis]');
        $I->seeElement('[data-trp-chart="attempts"] svg');
        $I->seeElement('[data-trp-chart="score"] svg');
        $I->seeElement('[data-trp-chart="duration"] svg');
        $I->dontSeeElement('[data-trp-chart="mistakes"]');
        $I->dontSeeElement('[data-trp-chart="providers"]');
        // Nobody has the 5 completed attempts a place on the lists needs.
        $I->see('Nobody has 5 or more completed trainings', '[data-trp-best]');
        $I->dontSee('Fixture A9');
        // The newest trainings are on the page itself, the same seven; the trends are folded away under them.
        $I->seeNumberOfElements('[data-trp-latest] [data-trp-attempt]', 7);
        $I->seeLink('View result', '/ai-training/attempt/' . $this->fixture->publicIds['A3'] . '/result');
        $I->dontSeeElement('details[data-trp-trends][open]');
    }

    public function traineePerformanceShowsTheManagementColumns(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/admin/ai-training-reports/trainees' . self::PERIOD);

        $I->see('TRF Alice', '[data-trp-people]');
        foreach (['Attempts', 'Completed', 'Unique orders', 'Average score', 'Average call time', 'Total call time', 'Performance', 'Last training'] as $column) {
            $I->see($column, '[data-trp-people] thead');
        }
        $I->dontSee('Serious', '[data-trp-people]');
        $I->see('80%', '[data-trp-person="person:' . F::P1 . '"] [data-trp-avg]');
        $I->see('Not enough attempts yet', '[data-trp-person="person:' . F::P1 . '"]', 'three completed attempts: below the approved five');
        $I->see('N/A', '[data-trp-person="person:' . F::P3 . '"] [data-trp-avg]');
        $I->see('0%', '[data-trp-person="person:' . F::P2 . '"] [data-trp-avg]', 'the Login as User attempt (100 %) is left out');

        // The Login as User filter is hidden, so an old link asking to include those attempts changes nothing.
        $I->amOnPage('/admin/ai-training-reports/trainees' . self::PERIOD . '&as_user=include');
        $I->see('0%', '[data-trp-person="person:' . F::P2 . '"] [data-trp-avg]');

        $I->amOnPage('/admin/ai-training-reports/trainees' . self::PERIOD . '&columns=all');
        $I->see('−20 pts', '[data-trp-person="person:' . F::P1 . '"] [data-trp-change]');

        $I->amOnPage('/admin/ai-training-reports/trainees' . self::PERIOD . '&band=insufficient');
        $I->see('TRF Alice', '[data-trp-people]');
        $I->see('TRF Bob', '[data-trp-people]');
        $I->dontSee('TRF Carol', '[data-trp-people]');
    }

    public function oneTraineesReportShowsTheirHistory(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/admin/ai-training-reports/trainee/person/' . F::P1 . self::PERIOD);

        $I->seeResponseCodeIs(200);
        $I->see('TRF Alice', 'h1');
        $I->see('trf_alice');
        $I->see('80%', '[data-trp-summary]');
        $I->see('Highest score', '[data-trp-summary]');
        $I->see('Not enough attempts yet', '[data-trp-performance]');
        $I->seeElement('[data-trp-chart="score-trend"] svg');
        $I->seeElement('[data-trp-attempt="' . $this->fixture->publicIds['A3'] . '"]');
        $I->seeLink('View result', '/ai-training/attempt/' . $this->fixture->publicIds['A3'] . '/result');
        $I->dontSeeElement('[data-trp-attempt="' . $this->fixture->publicIds['A6'] . '"]');
        $I->dontSee('Prompt');

        $I->amOnPage('/admin/ai-training-reports/trainee/person/987655999' . self::PERIOD);
        $I->seeResponseCodeIs(404);
    }

    public function storesAndAttemptsShowTheManagementColumns(WebTester $I): void
    {
        $this->signIn($I);

        $I->amOnPage('/admin/ai-training-reports/stores' . self::PERIOD);
        $I->see('TRF Store One', '[data-trp-store="' . F::S1 . '"]');
        $I->see('60%', '[data-trp-store="' . F::S1 . '"] [data-trp-avg]');
        $I->dontSee('Serious', '[data-trp-stores]');

        $I->amOnPage('/admin/ai-training-reports/store/' . F::S2 . self::PERIOD);
        $I->see('TRF Store Two', 'h1');
        $I->see('TRF Alice', '[data-trp-store-people]');
        $I->seeElement('[data-trp-history] [data-trp-attempt="' . $this->fixture->publicIds['A3'] . '"]');

        $I->amOnPage('/admin/ai-training-reports/attempts' . self::PERIOD . '&order=101');
        $I->see('3 attempts');
        $I->see('Practice order', '[data-trp-attempts] thead');
        // Who trained and in which role, on every row.
        $I->see('Trainee', '[data-trp-attempt="' . $this->fixture->publicIds['A1'] . '"]');
        $I->see('Agent', '[data-trp-attempt="' . $this->fixture->publicIds['A2'] . '"]');
        foreach (['Prompt', 'Model', 'Serious', 'ID '] as $technical) {
            $I->dontSee($technical, '[data-trp-attempts]');
        }
        // "Who is included" is hidden: an old role=all link still leaves the administrator's attempt out.
        $I->amOnPage('/admin/ai-training-reports/attempts' . self::PERIOD . '&role=all');
        $I->see('7 attempts', '.trp-pager');
    }

    /** The filters a manager needs, nothing else — and the hidden scope filters' defaults always apply. */
    public function theFiltersAreSimpleAndTheDefaultsHold(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/admin/ai-training-reports/attempts' . self::PERIOD);

        foreach (['From', 'To', 'Trainee or agent', 'Store', 'Order type', 'Status', 'AI customer', 'Original order number', 'Attempt type', 'Score range (%)'] as $label) {
            $I->see($label, '[data-trp-filters]');
        }
        foreach (['Who is included', 'Login as User', 'Order source'] as $hidden) {
            $I->dontSee($hidden, '[data-trp-filters]');
        }
        foreach (['role', 'as_user', 'source'] as $name) {
            $I->dontSeeElement('[data-trp-filters] [name="' . $name . '"]');
        }
        $I->dontSeeElement('details.trp-filters__more[open]');

        $I->amOnPage('/admin/ai-training-reports/attempts' . self::PERIOD . '&attempt=first');
        $I->seeElement('details.trp-filters__more[open]');
        $I->see('5 attempts', '.trp-pager');

        // Old links cannot widen a report while those filters are hidden.
        $stale = '&role=all&as_user=include&source=case';
        $I->amOnPage('/admin/ai-training-reports' . self::PERIOD . $stale);
        $I->see('7', '[data-trp-kpis]');
        $I->amOnPage('/admin/ai-training-reports/attempts' . self::PERIOD . $stale . '&export=csv');
        Assert::assertSame(8, substr_count(trim($I->grabPageSource()), "\n") + 1, 'the header and the same seven attempts');
        $I->amOnPage('/admin/ai-training-reports/attempts' . self::PERIOD . '&person=admin:' . F::ADMIN_ACTOR);
        $I->see('7 attempts', '.trp-pager');
        $I->dontSeeElement('[data-trp-chip="person"]');
        $I->amOnPage('/admin/ai-training-reports/trainee/admin/' . F::ADMIN_ACTOR . self::PERIOD);
        $I->seeResponseCodeIs(404);

        // A trainee's own page has no trainee search; a store's page has no store choice.
        $I->amOnPage('/admin/ai-training-reports/trainee/person/' . F::P1 . self::PERIOD);
        $I->dontSeeElement('[data-trp-filters] [name="q"]');
        $I->amOnPage('/admin/ai-training-reports/store/' . F::S1 . self::PERIOD);
        $I->dontSeeElement('[data-trp-filters] [name="store"]');
    }

    public function exportsAreCsvOfTheWholeFilteredList(WebTester $I): void
    {
        $this->signIn($I);

        // per_page/page are ignored by an export: every filtered row, not one page.
        $I->amOnPage('/admin/ai-training-reports/attempts' . self::PERIOD . '&per_page=25&page=2&export=csv');
        $csv = $I->grabPageSource();
        Assert::assertStringStartsWith("\xEF\xBB\xBF" . '"Training date (local)",Trainee,Store,"Original order","Practice order"', $csv);
        Assert::assertSame(8, substr_count(trim($csv), "\n") + 1, 'the header and the seven attempts');
        Assert::assertStringContainsString('"TRF Carol"', $csv, 'A8, the cancelled attempt, is a row');
        Assert::assertStringNotContainsString('Fixture A9', $csv, 'the administrator is left out by default');
        Assert::assertStringNotContainsString(',103,', $csv, 'A12 (order 103, Login as User) is left out by default');
        Assert::assertStringNotContainsString('gpt-realtime', $csv, 'no technical columns');

        $I->amOnPage('/admin/ai-training-reports/trainees' . self::PERIOD . '&export=csv');
        $people = $I->grabPageSource();
        Assert::assertStringStartsWith("\xEF\xBB\xBF" . 'Trainee,Username,Role', $people);
        Assert::assertStringContainsString('"TRF Alice",trf_alice,Trainee,Active,4,3,1,3,80,100,60,60,-20,00:02:17,00:07:20,"Not enough attempts yet","2031-11-08 10:00"', $people);
        Assert::assertStringContainsString('"Average call time (hh:mm:ss)","Total call time (hh:mm:ss)"', $people);
        Assert::assertStringNotContainsString('Serious', $people);

        foreach (['/stores' => 'Store,"Store ID",Trainees', '/trainee/person/' . F::P1 => '"Training date (local)"'] as $path => $head) {
            $I->amOnPage('/admin/ai-training-reports' . $path . self::PERIOD . '&export=csv');
            Assert::assertStringStartsWith("\xEF\xBB\xBF" . $head, $I->grabPageSource(), $path);
        }
    }

    private function signIn(WebTester $I): void
    {
        $I->amOnPage('/login');
        $I->submitForm('form', ['username' => self::ADMIN, 'password' => self::PASSWORD]);
    }

    private function cleanup(): void
    {
        $ids = (new Query($this->connection))->select('id')->from('{{%admin_users}}')->where(['username' => self::ADMIN])->column();
        if ($ids !== []) {
            $this->connection->createCommand()->delete('{{%ai_training_preferences}}', ['actor_type' => 'ADMIN', 'actor_id' => $ids])->execute();
            $this->connection->createCommand()->delete('{{%admin_users}}', ['id' => $ids])->execute();
        }
    }
}
