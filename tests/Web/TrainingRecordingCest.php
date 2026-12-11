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

use function bin2hex;
use function dirname;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function random_bytes;
use function strlen;
use function substr;
use function substr_count;

/**
 * Training call recordings for administrators: the Recording column and filter of AI Training Reports, the player on
 * the result page, and the protected audio address (whole file, a byte range for seeking, a download) — never for a
 * guest, never a file that is not a finished recording. One fixture attempt (A1) carries a recording; its file is a
 * small WebM written under the default AI_TRAINING_RECORDING_DIR and removed afterwards.
 */
final class TrainingRecordingCest
{
    private const ADMIN = '__kf_training_recording_admin__';
    private const PASSWORD = 'TrainingRecordingPassw0rd!secure';
    private const PERIOD = '?from=' . F::FROM . '&to=' . F::TO;
    private const AUDIO = "\x1A\x45\xDF\xA3" . 'fake-webm-body-for-the-range-tests-0123456789';

    private ConnectionInterface $connection;
    private F $fixture;
    private string $recordingId = '';
    private string $file = '';

    public function _before(WebTester $I): void
    {
        $this->connection = IntegrationDb::connectOrSkip();
        $this->cleanup();
        (new DbAdminUserRepository($this->connection, new SystemClock()))->create(self::ADMIN, (new NativePasswordHasher())->hash(self::PASSWORD));
        $this->fixture = new F($this->connection);
        $this->fixture->seed();

        // A1 was selected for recording (its person's 5th) and its call was recorded and closed.
        $attemptId = $this->fixture->ids['A1'];
        $this->connection->createCommand()->update('{{%ai_training_attempts}}', ['recording_seq' => 5, 'recording_selected' => 1], ['id' => $attemptId])->execute();
        $this->recordingId = bin2hex(random_bytes(16));
        $name = '2031-11/' . $this->fixture->publicIds['A1'] . '-1.webm';
        $this->connection->createCommand()->insert('{{%ai_training_call_recordings}}', [
            'public_id' => $this->recordingId, 'attempt_id' => $attemptId, 'call_no' => 1, 'status' => 'available', 'file_name' => $name,
            'mime' => 'audio/webm', 'bytes' => strlen(self::AUDIO), 'chunks' => 1, 'duration_seconds' => 95, 'ai_provider' => 'openai',
            'started_at' => '2031-11-05 15:00:00', 'finished_at' => '2031-11-05 15:02:00', 'created_at' => '2031-11-05 15:00:00', 'updated_at' => '2031-11-05 15:02:00',
        ])->execute();
        // A2 was selected too, but nothing usable was saved.
        $this->connection->createCommand()->update('{{%ai_training_attempts}}', ['recording_seq' => 10, 'recording_selected' => 1], ['id' => $this->fixture->ids['A2']])->execute();

        $this->file = dirname(__DIR__, 2) . '/runtime/ai-training-recordings/' . $name;
        if (!is_dir(dirname($this->file))) {
            mkdir(dirname($this->file), 0770, true);
        }
        file_put_contents($this->file, self::AUDIO);
    }

    public function _after(WebTester $I): void
    {
        @unlink($this->file);
        $this->fixture->cleanup();
        $this->cleanup();
    }

    public function aGuestNeverReachesARecording(WebTester $I): void
    {
        $I->amOnPage('/admin/ai-training-reports/recording/' . $this->recordingId);
        $I->seeCurrentUrlEquals('/login');
    }

    public function theAttemptsTableHasARecordingColumnAndFilter(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/admin/ai-training-reports/attempts' . self::PERIOD);
        $I->see('Recording', '[data-trp-attempts] thead');
        $I->seeElement('[data-trp-attempt="' . $this->fixture->publicIds['A1'] . '"] [data-trp-recording="available"] a[href$="#aot-recording"]');
        $I->see('Unavailable', '[data-trp-attempt="' . $this->fixture->publicIds['A2'] . '"] [data-trp-recording="unavailable"]');
        $I->see('—', '[data-trp-attempt="' . $this->fixture->publicIds['A3'] . '"] [data-trp-recording="none"]');
        $I->seeElement('select[name="recording"] option[value="available"]');

        $I->amOnPage('/admin/ai-training-reports/attempts' . self::PERIOD . '&recording=available');
        $I->see('1 attempt', '.trp-pager');
        $I->seeElement('[data-trp-attempt="' . $this->fixture->publicIds['A1'] . '"]');
        $I->amOnPage('/admin/ai-training-reports/attempts' . self::PERIOD . '&recording=none');
        $I->dontSeeElement('[data-trp-attempt="' . $this->fixture->publicIds['A1'] . '"]');
        $I->seeElement('[data-trp-attempt="' . $this->fixture->publicIds['A2'] . '"]');

        // The trainee's own report shows the same column.
        $I->amOnPage('/admin/ai-training-reports/trainee/person/' . F::P1 . self::PERIOD);
        $I->seeElement('[data-trp-history] [data-trp-recording="available"]');
    }

    public function theResultPageHasThePlayerAndTheAudioIsProtectedAndSeekable(WebTester $I): void
    {
        $this->signIn($I);
        $I->amOnPage('/ai-training/attempt/' . $this->fixture->publicIds['A1'] . '/result');
        $I->see('Training call recording', '#aot-recording');
        $I->seeElement('#aot-recording audio[src="/admin/ai-training-reports/recording/' . $this->recordingId . '"]');
        $I->seeElement('#aot-recording a[href="/admin/ai-training-reports/recording/' . $this->recordingId . '?download=1"]');
        $I->seeElement('#aot-recording select[data-aot-recording-speed]');

        $url = '/admin/ai-training-reports/recording/' . $this->recordingId;
        $I->amOnPage($url);
        $I->seeResponseCodeIs(200);
        Assert::assertSame(self::AUDIO, $I->grabPageSource());

        $I->haveHttpHeader('Range', 'bytes=4-11');
        $I->amOnPage($url);
        $I->seeResponseCodeIs(206);
        Assert::assertSame(substr(self::AUDIO, 4, 8), $I->grabPageSource(), 'exactly the requested bytes (seeking)');
        $I->haveHttpHeader('Range', 'bytes=999-');
        $I->amOnPage($url);
        $I->seeResponseCodeIs(416);
        $I->deleteHeader('Range');

        $I->amOnPage($url . '?download=1');
        $I->seeResponseCodeIs(200);
        Assert::assertSame(self::AUDIO, $I->grabPageSource(), 'the download is the whole file');

        // An unknown recording, or one that is not finished, is the same 404.
        $I->amOnPage('/admin/ai-training-reports/recording/' . str_repeat('0', 32));
        $I->seeResponseCodeIs(404);
        $this->connection->createCommand()->update('{{%ai_training_call_recordings}}', ['status' => 'failed'], ['public_id' => $this->recordingId])->execute();
        $I->amOnPage($url);
        $I->seeResponseCodeIs(404);
    }

    public function anOrdersResultsListHasAPlayButtonAndPopupForAdministratorsOnly(WebTester $I): void
    {
        $results = '/ai-training/order/original/' . F::S1 . '/101/results';

        // A guest never reaches the list (nor any recording).
        $I->amOnPage($results);
        $I->dontSeeElement('[data-aot-rec-open]');

        $this->signIn($I);
        $I->amOnPage($results);
        $I->see('Recording', 'table thead th');
        // A1 has a playable recording: a play button that opens ITS popup with the result page's player and Download.
        $dialog = 'aot-rec-' . $this->fixture->publicIds['A1'];
        $I->seeElement('button[data-aot-rec-open="' . $dialog . '"]');
        $I->seeElement('dialog#' . $dialog . ' audio[data-aot-recording-player][preload="none"][src="/admin/ai-training-reports/recording/' . $this->recordingId . '"]');
        $I->seeElement('dialog#' . $dialog . ' select[data-aot-recording-speed]');
        $I->seeElement('dialog#' . $dialog . ' a[href="/admin/ai-training-reports/recording/' . $this->recordingId . '?download=1"]');
        // A2 was selected but saved nothing usable, A10 was never recorded: a dash, no button, no popup.
        $I->dontSeeElement('[data-aot-rec-open="aot-rec-' . $this->fixture->publicIds['A2'] . '"]');
        $I->dontSeeElement('dialog#aot-rec-' . $this->fixture->publicIds['A2']);
        $I->dontSeeElement('[data-aot-rec-open="aot-rec-' . $this->fixture->publicIds['A10'] . '"]');
        Assert::assertSame(1, substr_count($I->grabPageSource(), 'data-aot-rec-open='), 'one play button: the one recorded attempt');

        // A failed recording is no longer playable: the button goes, the column stays.
        $this->connection->createCommand()->update('{{%ai_training_call_recordings}}', ['status' => 'failed'], ['public_id' => $this->recordingId])->execute();
        $I->amOnPage($results);
        $I->see('Recording', 'table thead th');
        $I->dontSeeElement('[data-aot-rec-open]');
        $I->dontSeeElement('dialog[data-aot-rec-dialog]');
    }

    public function aRecordingItsPageNeverClosedIsClosedAsPartialWhenAnAdministratorOpensIt(WebTester $I): void
    {
        // The trainee's page went away mid-call long ago: the row still says "recording" and nothing else will close it.
        $this->connection->createCommand()->update(
            '{{%ai_training_call_recordings}}',
            ['status' => 'recording', 'finished_at' => null, 'duration_seconds' => null, 'updated_at' => '2026-01-05 15:02:00'],
            ['public_id' => $this->recordingId],
        )->execute();

        $this->signIn($I);
        $I->amOnPage('/ai-training/attempt/' . $this->fixture->publicIds['A1'] . '/result');
        $I->seeElement('#aot-recording audio[src="/admin/ai-training-reports/recording/' . $this->recordingId . '"]');
        $I->see('partial (the end of the call was not saved)', '#aot-recording');
        $row = (new Query($this->connection))->select(['status', 'finished_at'])->from('{{%ai_training_call_recordings}}')->where(['public_id' => $this->recordingId])->one();
        Assert::assertSame('partial', $row['status'] ?? null, 'closed on opening, not merely shown as partial');
        Assert::assertNotNull($row['finished_at'] ?? null);

        $I->amOnPage('/admin/ai-training-reports/recording/' . $this->recordingId);
        $I->seeResponseCodeIs(200);
        Assert::assertSame(self::AUDIO, $I->grabPageSource(), 'a file ffmpeg cannot remux is kept as it arrived');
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
            $this->connection->createCommand()->delete('{{%admin_users}}', ['id' => $ids])->execute();
        }
    }
}
