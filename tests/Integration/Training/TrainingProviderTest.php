<?php

declare(strict_types=1);

namespace App\Tests\Integration\Training;

use App\Tests\Support\IntegrationDb;
use App\Training\Domain\TrainingAttempt;
use App\Training\Infrastructure\DbTrainingAttemptRepository;
use App\Training\Infrastructure\DbTrainingPreferenceRepository;
use Codeception\Test\Unit;
use DateTimeImmutable;
use DateTimeZone;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Query\Query;

use function str_ends_with;

/**
 * Which AI voice provider an attempt uses, as the database records it — and each person's choice for their next
 * attempt. Verified on rows:
 *
 *  - a new attempt records the provider, model and voice it was created with;
 *  - a draft whose call never connected may take a new choice; once a call connected, never again
 *    (Continue Training and Call Again keep the attempt's own provider);
 *  - a row written without a provider (every attempt before this feature) reads as OpenAI with no model;
 *  - the CHECK refuses an unknown provider;
 *  - preferences are per person and saved once (upsert); call metrics are stored per call number.
 *
 * Synthetic rows only.
 */
final class TrainingProviderTest extends Unit
{
    private const STORE = 987655988;
    private const ORDER = 4343;
    private const ME = 987650071;
    private const OTHER = 987650072;

    private ConnectionInterface $connection;
    private DbTrainingAttemptRepository $repo;
    private DbTrainingPreferenceRepository $preferences;

    protected function _before(): void
    {
        $this->connection = IntegrationDb::connectOrSkip();

        if (!str_ends_with((string) $this->connection->createCommand('SELECT DATABASE()')->queryScalar(), '_test')) {
            self::markTestSkipped('Writes rows; run with DB_NAME set to a *_test database.');
        }

        $this->repo = new DbTrainingAttemptRepository($this->connection);
        $this->preferences = new DbTrainingPreferenceRepository($this->connection);
        $this->cleanup();
    }

    protected function _after(): void
    {
        if (isset($this->connection)) {
            $this->cleanup();
        }
    }

    public function testANewAttemptRecordsItsProviderModelAndVoice(): void
    {
        $gemini = $this->start(self::ME, 'gemini', 'gemini-4-live', 'Kore');
        self::assertSame(['gemini', 'gemini-4-live', 'Kore'], [$gemini->aiProvider, $gemini->aiModel, $gemini->aiVoice]);

        $openai = $this->start(self::OTHER, 'openai', 'gpt-realtime-2.1', 'marin');
        self::assertSame(['openai', 'gpt-realtime-2.1', 'marin'], [$openai->aiProvider, $openai->aiModel, $openai->aiVoice]);
    }

    public function testADraftTakesANewChoiceButAStartedAttemptKeepsItsProvider(): void
    {
        $draft = $this->start(self::ME, 'openai', 'gpt-realtime-2.1', 'marin');

        // Never called: the person's new choice is adopted (nothing was said or counted yet).
        self::assertTrue($this->repo->adoptProvider($draft->id, 'gemini', 'gemini-4-live', 'Kore', $this->at('10:01:00')));
        self::assertSame('gemini', $this->repo->find($draft->publicId)?->aiProvider);

        // First call connected: fixed for good — Continue Training and Call Again use it.
        self::assertTrue($this->repo->markCallConnected($draft->id, $this->at('10:02:00'))['ok']);
        self::assertFalse($this->repo->adoptProvider($draft->id, 'openai', 'gpt-realtime-2.1', 'marin', $this->at('10:03:00')));
        $started = $this->repo->find($draft->publicId);
        self::assertSame(['gemini', 'gemini-4-live', 'Kore'], [$started?->aiProvider, $started?->aiModel, $started?->aiVoice]);

        // Start Training again resumes the same attempt with its own provider, whatever is asked now.
        $resumed = $this->start(self::ME, 'openai', 'gpt-realtime-2.1', 'marin');
        self::assertSame($draft->id, $resumed->id);
        self::assertSame('gemini', $resumed->aiProvider);

        // A finished attempt is never changed either.
        $this->repo->complete($draft->id, ['score' => 80.0, 'finished_at' => '2026-12-09 10:10:00'], $this->at('10:10:00'));
        self::assertFalse($this->repo->adoptProvider($draft->id, 'openai', null, null, $this->at('10:11:00')));
    }

    public function testRowsWrittenBeforeTheFeatureReadAsOpenAiWithNoModel(): void
    {
        $this->connection->createCommand()->insert('{{%ai_training_attempts}}', [
            'public_id' => str_repeat('c', 32), 'source' => 'original', 'account_id' => self::STORE, 'source_order_id' => self::ORDER,
            'actor_type' => 'ADMIN', 'actor_id' => self::ME, 'actor_name' => 'Old', 'status' => 'COMPLETED', 'call_status' => 'ENDED',
            'expected_json' => '{}', 'scenario_json' => '{}', 'state_json' => '{}', 'transcript_json' => '[]',
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ])->execute();

        $old = $this->repo->find(str_repeat('c', 32));
        self::assertSame('openai', $old?->aiProvider, 'the column default states what every earlier attempt used');
        self::assertNull($old?->aiModel, 'never back-filled with a guessed model');
    }

    public function testAnUnknownProviderIsRefusedByTheDatabase(): void
    {
        try {
            $this->start(self::ME, 'bogus', null, null);
            self::fail('an unknown provider must not be stored');
        } catch (\RuntimeException) {
            // The CHECK refused the row (openOrCreate reports it as not created).
        }
        self::assertSame(0, (int) (new Query($this->connection))->from('{{%ai_training_attempts}}')->where(['account_id' => self::STORE])->count());

        $this->expectException(IntegrityException::class);
        $this->preferences->save('ADMIN', self::ME, 'bogus', $this->at('10:00:00'));
    }

    public function testPreferencesArePerPersonAndSavedOnce(): void
    {
        self::assertNull($this->preferences->providerFor('ADMIN', self::ME));

        $this->preferences->save('ADMIN', self::ME, 'gemini', $this->at('10:00:00'));
        $this->preferences->save('ADMIN', self::ME, 'openai', $this->at('10:01:00'));
        $this->preferences->save('ADMIN', self::ME, 'gemini', $this->at('10:02:00'));
        $this->preferences->save('TRAINEE', self::ME, 'openai', $this->at('10:02:00'));

        self::assertSame('gemini', $this->preferences->providerFor('ADMIN', self::ME));
        self::assertSame('openai', $this->preferences->providerFor('TRAINEE', self::ME), 'the same id under another type is another person');
        self::assertNull($this->preferences->providerFor('ADMIN', self::OTHER));
        self::assertSame(1, (int) (new Query($this->connection))->from('{{%ai_training_preferences}}')->where(['actor_type' => 'ADMIN', 'actor_id' => self::ME])->count());
    }

    public function testCallMetricsAreStoredPerCallInTheCallDoneWrite(): void
    {
        $a = $this->start(self::ME, 'gemini', 'gemini-4-live', 'Kore');
        $this->repo->markCallConnected($a->id, $this->at('10:01:00'));
        $this->repo->recordCallEnd($a->id, 1, 42, [['role' => 'agent', 'text' => 'Hi']], 'manual', $this->at('10:02:00'), ['provider' => 'gemini', 'model' => 'gemini-4-live', 'latencyMs' => [900, 1200]]);
        $this->repo->markCallConnected($a->id, $this->at('10:03:00'));
        $this->repo->recordCallEnd($a->id, 2, 10, [], 'manual', $this->at('10:04:00'), ['provider' => 'gemini', 'model' => 'gemini-4-live', 'latencyMs' => [700]]);
        // A repeated call-done without measurements keeps the stored ones.
        $this->repo->recordCallEnd($a->id, 2, 0, [], 'manual', $this->at('10:04:30'), null);

        $saved = $this->repo->find($a->publicId);
        self::assertNotNull($saved);
        self::assertSame([[900, 1200], [700]], array_map(static fn(array $m) => $m['latencyMs'], $saved->callMetrics()));
        self::assertSame(52, $saved->callSeconds);
        self::assertSame([['role' => 'agent', 'text' => 'Hi']], $saved->transcript, 'the conversation is stored as before');
    }

    /** Each call records which version of its provider's customer instructions it was given (none: nothing). */
    public function testEachCallRecordsThePromptVersionItWasGiven(): void
    {
        $a = $this->start(self::ME, 'gemini', 'gemini-4-live', 'Kore');
        $this->repo->markCallConnected($a->id, $this->at('10:01:00'), 120, null, 'gemini-customer-2026-12-10.1');
        $this->repo->recordCallEnd($a->id, 1, 30, [], 'manual', $this->at('10:02:00'));
        $this->repo->markCallConnected($a->id, $this->at('10:03:00'), 120, null, 'gemini-customer-2026-12-11.1');
        $this->repo->recordCallEnd($a->id, 2, 20, [], 'manual', $this->at('10:04:00'));
        $this->repo->markCallConnected($a->id, $this->at('10:05:00'));

        $saved = $this->repo->find($a->publicId);
        self::assertNotNull($saved);
        self::assertSame(['1' => 'gemini-customer-2026-12-10.1', '2' => 'gemini-customer-2026-12-11.1'], $saved->state['prompts'] ?? null);
        self::assertSame(3, $saved->state['connects'] ?? null);
    }

    private function start(int $actorId, string $provider, ?string $model, ?string $voice): TrainingAttempt
    {
        return $this->repo->openOrCreate('original', self::STORE, self::ORDER, 'ADMIN', $actorId, 'Person ' . $actorId, ['items' => []], ['version' => 2, 'items' => []], $this->at('10:00:00'), ['ADMIN'], $provider, $model, $voice);
    }

    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-09 ' . $time, new DateTimeZone('UTC'));
    }

    private function cleanup(): void
    {
        $this->connection->createCommand()->delete('{{%ai_training_attempts}}', ['account_id' => self::STORE])->execute();
        $this->connection->createCommand()->delete('{{%ai_training_preferences}}', ['actor_id' => [self::ME, self::OTHER]])->execute();
    }
}
