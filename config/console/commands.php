<?php

declare(strict_types=1);

use App\Console;

return [
    'hello' => Console\HelloCommand::class,
    'kf:health' => Console\HealthCommand::class,
    // Run this BEFORE migrate:up, every time. Configuration cannot answer "which database am I about
    // to change" reliably — an env override, a .env edit and a server variable all claim to, and the
    // winner depends on load order. This asks the server, and refuses anything it cannot prove local.
    'kf:db:where' => App\Shared\Console\WhereAmIDbCommand::class,
    'kf:admin:create' => App\Auth\Console\CreateAdminCommand::class,
    'kf:openai:ping' => App\Ai\OpenAi\Console\OpenAiPingCommand::class,
    'kf:worker:run' => App\Worker\Console\RunWorkerCommand::class,
    // Deliberately NOT a drainer inside kf:worker:run: a transcription holds one core for ~94 seconds,
    // and running it in that loop would stall document processing and Order58 sync behind it. Separate
    // command, separate lock file, separate schedule.
    'kf:audio:worker' => App\AudioToText\Console\AudioTranscriptionWorkerCommand::class,
    // Separate from kf:audio:worker for the mirror-image reason. That one processes at most ONE job per
    // tick, so generating speech inside it would spend a transcription slot and halve the rate at which
    // recordings turn into text. The two do not contend either — transcription is CPU-bound, this waits
    // on HTTPS — so they run side by side, each with its own lock file and schedule.
    'kf:audio:tts-worker' => App\AudioToText\Console\AudioTtsWorkerCommand::class,
    // Read-only unless asked otherwise, and even then it writes one diagnostic column and nothing
    // else. Not scheduled: it answers a question somebody is asking, rather than keeping anything
    // up to date.
    'kf:audio:diagnose-speaker-review' => App\AudioToText\Console\SpeakerReviewDiagnosisCommand::class,
    'kf:audio:link-call-sessions' => App\AudioToText\Console\LinkCallSessionsCommand::class,
    'kf:documents:recover' => App\Worker\Console\RecoverDocumentsCommand::class,
    'kf:ai:reconcile' => App\Worker\Console\ReconcileCommand::class,
    'kf:order58:reconcile-active' => App\Order58\Console\ReconcileActiveStatusCommand::class,
    'kf:order58:schedule-agents' => App\Order58\Console\ScheduleAgentsSyncCommand::class,
    'kf:order58:schedule-knowledge' => App\Order58\Console\ScheduleKnowledgeSyncCommand::class,
    'kf:order58:schedule-rules' => App\Order58\Console\ScheduleRulesSyncCommand::class,
    // Its own command rather than a drainer inside kf:worker:run, for the reason the transcription
    // worker is: it downloads megabytes over a third-party network and then waits on the audio
    // pipeline, and running that in the shared worker would stall documents and sync behind it.
    'kf:order58:import-recordings' => App\Order58\Console\ImportRecordingsCommand::class,
    // Case Order call sessions and WAV links, filled from the payloads already stored. Dry run unless
    // --write; makes no request to Order58 and touches no order or line. Not scheduled: the Case Order
    // synchronisation keeps the links current, and this is the one-off for what was stored before.
    'kf:order58:call-recordings:backfill' => App\Order58\Console\BackfillCallRecordingsCommand::class,
    // Each Case Order recording's length, measured once (one HEAD request) and stored, for the
    // recording-duration rule on Manage Orders and Practice Orders. Bounded per run; NOT scheduled —
    // the operator installs a timer when ready (docs/server/systemd/knowledge-forge-order58-durations.*).
    'kf:order58:call-recordings:measure-durations' => App\Order58\Console\MeasureRecordingDurationsCommand::class,
    // Order Testing's demo-order mirror, for a shell: the administrator's route to the same work is
    // the "Sync demo orders" button on /order-testing, and both call one service under one lock.
    //
    // NOT scheduled, and deliberately so — demo-order import is manual by decision, not by omission.
    // Nothing in this project runs it on a timer, and this command exists for server-side and
    // debugging use rather than as something for a scheduler to call.
    'kf:order-testing:import-demo-orders' => App\OrderTesting\Console\ImportDemoOrdersCommand::class,
    // One-off. The three payment-detail fields are held out of the content hash on purpose, so a
    // re-sync reads an existing order as unchanged and skips it — correctly, and for ever. This is
    // the only thing that fills them in on rows stored before they were kept. Dry run unless --write.
    'kf:order-testing:payment-details:backfill' => App\OrderTesting\Console\BackfillPaymentDetailsCommand::class,

    // ONE order's original line items, from a shell. The same service both manual buttons call; two
    // required arguments and no "all" mode, so it cannot turn into a backfill.
    'kf:rules:reconcile-global' => App\Rules\Console\ReconcileGlobalProjectionsCommand::class,
    'kf:rules:repair-lifecycle' => App\Rules\Console\RepairRuleLifecycleCommand::class,
    'kf:rules:retire-store-projections' => App\Rules\Console\RetireStoreRuleProjectionsCommand::class,
    'chat:thread-merge-report' => App\Chat\Console\ThreadMergeReportCommand::class,
    'chat:participant-backfill-report' => App\Chat\Console\ParticipantBackfillReportCommand::class,
    'kf:ai-training:diagnose-practice' => App\Training\Console\DiagnosePracticeOrderCommand::class,
    'kf:ai-training:recordings:prune' => App\Training\Console\PruneCallRecordingsCommand::class,
];
