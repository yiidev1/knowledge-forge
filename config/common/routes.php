<?php

declare(strict_types=1);

use App\Agent\Web\Chat as AgentChat;
use App\Agent\Web\Home as AgentHome;
use App\Agent\Web\Login as AgentLogin;
use App\Agent\Web\Logout as AgentLogout;
use App\Agent\Web\Middleware\RequireAiTrainingAccessMiddleware;
use App\Agent\Web\Middleware\RequireAgentMiddleware;
use App\Agent\Web\Middleware\RequireOrder58SessionMiddleware;
use App\Agent\Web\Middleware\RequireOrderTestingAccessMiddleware;
use App\Agent\Web\Middleware\RequirePracticeOrdersMiddleware;
use App\Agent\Web\PracticeOrders as AgentPracticeOrders;
use App\Agent\Web\RuleChat as AgentRuleChat;
use App\Agent\Web\Sources as AgentSources;
use App\Ai\Web\Usage;
use App\AudioToText\Web as AudioToText;
use App\AudioToText\Web\AudioToTextRoute;
use App\AudioToText\Web\OrderTesting;
use App\AudioToText\Web\OrderTesting\OrderTestingRoute;
use App\Auth\Web\Logout;
use App\Auth\Web\Middleware\RequireAdminMiddleware;
use App\Chat\Web as Chat;
use App\Chat\Web\RuleChat as AdminRuleChat;
use App\Document\Web as Doc;
use App\KnowledgeBase\Web as Kb;
use App\Order58\Web\Agents as Order58Agents;
use App\OrderTesting\Web as OrderTestingModule;
use App\Practice\Web as Practice;
use App\Order58\Web\DataManagement as Order58Data;
use App\Order58\Web\CallHistory as Order58CallHistory;
use App\Order58\Web\CaseOrders as Order58CaseOrders;
use App\Training\Web as Training;
use App\Order58\Web\CaseOrdersAdmin as Order58CaseOrdersAdmin;
use App\Order58\Web\CallRecordings as Order58CallRecordings;
use App\Order58\Web\Calls as Order58Calls;
use App\AudioToText\Web\AgentPracticeOrders as AgentPracticeOrdersSurface;
use App\AudioToText\Web\PracticeOrders as PracticeOrdersSurface;
use App\Order58\Web\StoreAudio as Order58StoreAudio;
use App\Order58\Web\StoreChat as Order58StoreChat;
use App\Order58\Web\Orders as Order58Orders;
use App\Order58\Web\Receipt as Order58Receipt;
use App\Order58\Web\RecentCalls as Order58RecentCalls;
use App\Order58\Web\RecordingAudio as Order58RecordingAudio;
use App\Order58\Web\OrderApiViewer as Order58OrderApiViewer;
use App\Order58\Web\RecordingApiDiagnostics as Order58RecordingApiDiagnostics;
use App\Order58\Web\Stores as Order58Stores;
use App\Order58\Web\TestRecordingApis as Order58TestRecordingApis;
use App\Order58\Web\TestRecordingChannels as Order58TestRecordingChannels;
use App\Reports\Web as Reports;
use App\TrainingReports\Web as TrainingReports;
use App\Rules\Web\Detail as RulesDetail;
use App\Rules\Web\GlobalBase as RulesGlobalBase;
use App\Rules\Web\Readiness as RulesReadiness;
use App\Rules\Web\Report as RulesReport;
use App\Rules\Web\Review as RulesReview;
use App\Rules\Web\RulesList as RulesList;
use App\Shared\Web\Middleware\DomainExceptionMiddleware;
use App\UserManagement\Web as UserManagement;
use App\Web\Dashboard;
use App\Web\SignIn;
use Yiisoft\Http\Method;
use Yiisoft\Router\Group;
use Yiisoft\Router\Route;

return [
    // Public authentication routes. No admin middleware here, or logging in would require being
    // logged in. CSRF still applies to the POST routes through the global middleware stack.
    //
    // ONE sign-in form for administrators, agents and operation users. Each is still verified by its own
    // login against its own accounts and lands in its own area; see App\Web\SignIn\SignInService.
    Route::get('/login')
        ->action(SignIn\ShowAction::class)
        ->name('auth.login.show'),
    Route::post('/login')
        ->action(SignIn\AuthenticateAction::class)
        ->name('auth.login'),

    // Return to Admin. In no group on purpose — at that moment the browser is signed in as the Order58 user,
    // so no administrator gate would admit it. The way back exists only in the server-side session that
    // started the impersonation; for anybody else it restores nothing. POST + CSRF.
    Route::post('/impersonation/stop')
        ->action(UserManagement\StopAction::class)
        ->name('impersonation.stop'),

    // The Order58 sign-in's old address. GET redirects to /login, so bookmarks, the agent gates and the
    // agent sign-out all still land on the one form; POST still signs an agent or operation user in, for a
    // form cached before the move. CSRF applies to the POST through the global middleware stack.
    Route::get('/agent/login')
        ->action(AgentLogin\ShowAction::class)
        ->name('agent.login.show'),
    Route::post('/agent/login')
        ->action(AgentLogin\AuthenticateAction::class)
        ->name('agent.login'),

    // Everything else requires an authenticated administrator. RequireAdminMiddleware re-loads the
    // account from the database on every request; DomainExceptionMiddleware turns a not-found domain
    // exception into a plain 404 instead of a 500.
    Group::create()
        ->middleware(RequireAdminMiddleware::class)
        ->middleware(DomainExceptionMiddleware::class)
        ->routes(
            Route::get('/')
                ->action(Dashboard\Action::class)
                ->name('dashboard'),
            Route::post('/logout')
                ->action(Logout\Action::class)
                ->name('auth.logout'),

            // Knowledge bases.
            Route::get('/knowledge-bases')
                ->action(Kb\Index\Action::class)
                ->name('kb.index'),
            Route::get('/knowledge-bases/create')
                ->action(Kb\Create\ShowAction::class)
                ->name('kb.create'),
            Route::post('/knowledge-bases')
                ->action(Kb\Create\StoreAction::class)
                ->name('kb.store'),
            Route::get('/knowledge-bases/{slug}')
                ->action(Kb\Show\Action::class)
                ->name('kb.show'),
            Route::get('/knowledge-bases/{slug}/edit')
                ->action(Kb\Edit\ShowAction::class)
                ->name('kb.edit'),
            Route::post('/knowledge-bases/{slug}')
                ->action(Kb\Edit\UpdateAction::class)
                ->name('kb.update'),
            Route::post('/knowledge-bases/{slug}/archive')
                ->action(Kb\Archive\Action::class)
                ->name('kb.archive'),
            Route::post('/knowledge-bases/{slug}/restore')
                ->action(Kb\Archive\Action::class)
                ->name('kb.restore'),
            Route::post('/knowledge-bases/{slug}/sync-order58-knowledge')
                ->action(Kb\SyncKnowledge\Action::class)
                ->name('kb.sync-order58-knowledge'),

            // Rules, nested under a knowledge base. reorder is declared before {ruleId} routes so the
            // literal segment wins over the parameter.
            Route::post('/knowledge-bases/{slug}/rules')
                ->action(Kb\Rules\StoreAction::class)
                ->name('kb.rules.store'),
            Route::post('/knowledge-bases/{slug}/rules/reorder')
                ->action(Kb\Rules\ReorderAction::class)
                ->name('kb.rules.reorder'),
            Route::post('/knowledge-bases/{slug}/rules/{ruleId:\d+}')
                ->action(Kb\Rules\UpdateAction::class)
                ->name('kb.rules.update'),
            Route::post('/knowledge-bases/{slug}/rules/{ruleId:\d+}/toggle')
                ->action(Kb\Rules\ToggleAction::class)
                ->name('kb.rules.toggle'),
            Route::post('/knowledge-bases/{slug}/rules/{ruleId:\d+}/delete')
                ->action(Kb\Rules\DeleteAction::class)
                ->name('kb.rules.delete'),

            // Documents, nested under a knowledge base.
            Route::post('/knowledge-bases/{slug}/documents')
                ->action(Doc\Upload\Action::class)
                ->name('kb.documents.upload'),
            Route::get('/knowledge-bases/{slug}/documents/{documentId:\d+}/view')
                ->action(Doc\View\Action::class)
                ->name('kb.documents.view'),
            Route::get('/knowledge-bases/{slug}/documents/{documentId:\d+}/download')
                ->action(Doc\Download\Action::class)
                ->name('kb.documents.download'),
            Route::post('/knowledge-bases/{slug}/documents/{documentId:\d+}/delete')
                ->action(Doc\Delete\Action::class)
                ->name('kb.documents.delete'),
            Route::post('/knowledge-bases/{slug}/documents/{documentId:\d+}/retry')
                ->action(Doc\Retry\Action::class)
                ->name('kb.documents.retry'),
            Route::post('/knowledge-bases/{slug}/documents/{documentId:\d+}/reindex')
                ->action(Doc\Reindex\Action::class)
                ->name('kb.documents.reindex'),
            Route::post('/knowledge-bases/{slug}/documents/{documentId:\d+}/process-now')
                ->action(Doc\ProcessNow\Action::class)
                ->name('kb.documents.process-now'),
            Route::post('/knowledge-bases/{slug}/documents/{documentId:\d+}/toggle')
                ->action(Doc\Toggle\Action::class)
                ->name('kb.documents.toggle'),
            Route::post('/knowledge-bases/{slug}/documents/{documentId:\d+}/reset-order58')
                ->action(Doc\ResetOrder58\Action::class)
                ->name('kb.documents.reset-order58'),

            // Manual text: a typed knowledge document. The edit form is nested under the document id; the
            // GET/POST pairs share a path but need distinct route names.
            Route::get('/knowledge-bases/{slug}/manual-text')
                ->action(Doc\ManualText\ShowAction::class)
                ->name('kb.manual-text.create'),
            Route::post('/knowledge-bases/{slug}/manual-text')
                ->action(Doc\ManualText\StoreAction::class)
                ->name('kb.manual-text'),
            Route::get('/knowledge-bases/{slug}/documents/{documentId:\d+}/edit')
                ->action(Doc\ManualText\EditAction::class)
                ->name('kb.documents.edit.show'),
            Route::post('/knowledge-bases/{slug}/documents/{documentId:\d+}/edit')
                ->action(Doc\ManualText\UpdateAction::class)
                ->name('kb.documents.edit'),

            // Chat: one persistent admin thread per knowledge base (slug identifies the thread).
            Route::get('/knowledge-bases/{slug}/chat')
                ->action(Chat\Index\Action::class)
                ->name('chat.index'),
            Route::post('/knowledge-bases/{slug}/chat')
                ->action(Chat\Start\Action::class)
                ->name('chat.start'),
            Route::get('/knowledge-bases/{slug}/chat/history')
                ->action(Chat\History\Action::class)
                ->name('chat.history'),
            // Read-only source transparency for this store chat: what knowledge / which rules it may use.
            // Declared before the {conversationId} routes; the digit constraint means there is no overlap.
            Route::get('/knowledge-bases/{slug}/chat/knowledge')
                ->action(Chat\Sources\KnowledgeAction::class)
                ->name('chat.sources.knowledge'),
            Route::get('/knowledge-bases/{slug}/chat/rules')
                ->action(Chat\Sources\StoreRulesAction::class)
                ->name('chat.sources.rules'),
            Route::get('/knowledge-bases/{slug}/chat/{conversationId:\d+}')
                ->action(Chat\Show\Action::class)
                ->name('chat.show'),
            Route::post('/knowledge-bases/{slug}/chat/{conversationId:\d+}')
                ->action(Chat\Ask\Action::class)
                ->name('chat.ask'),
            Route::post('/knowledge-bases/{slug}/chat/{conversationId:\d+}/messages/{messageId:\d+}/edit')
                ->action(Chat\EditMessage\Action::class)
                ->name('chat.message.edit'),
            // One cited source of an answer, as JSON for the source modal. Read-only; the document id is
            // checked against that answer's own citations, never trusted on its own.
            Route::get('/knowledge-bases/{slug}/chat/{conversationId:\d+}/messages/{messageId:\d+}/source/{documentId:\d+}')
                ->action(Chat\ShowSource\Action::class)
                ->name('chat.message.source'),
            Route::post('/knowledge-bases/{slug}/chat/{conversationId:\d+}/messages/{messageId:\d+}/regenerate')
                ->action(Chat\RegenerateMessage\Action::class)
                ->name('chat.message.regenerate'),
            // 1-10 feedback on an answer. Pure feedback: no provider call, and the answer is never altered.
            Route::post('/knowledge-bases/{slug}/chat/{conversationId:\d+}/messages/{messageId:\d+}/score')
                ->action(Chat\ScoreMessage\Action::class)
                ->name('chat.message.score'),
            Route::post('/knowledge-bases/{slug}/chat/{conversationId:\d+}/messages/{messageId:\d+}/dismiss-score')
                ->action(Chat\ScoreMessage\DismissAction::class)
                ->name('chat.message.score.dismiss'),

            // Admin chat report: agent usage, answer quality and ratings across every agent conversation.
            // Read-only — it renders aggregates and offers no action. Its cross-agent read path is separate
            // from the participant-owned chat services by design; those are not weakened to serve it.
            Route::get('/admin/reports/chat')
                ->action(Reports\Chat\Action::class)
                ->name('admin.reports.chat'),
            // The same report, as JSON, for the drill-down dialog. It takes the ordinary report filters, so a
            // drill-down link doubles as a plain page URL when JavaScript is off and the dialog's rows can
            // never disagree with the count that opened it.
            Route::get('/admin/reports/chat/detail')
                ->action(Reports\Chat\DetailAction::class)
                ->name('admin.reports.chat.detail'),

            // AI Training Reports: read-only management reports over AI Order Training's stored attempts (Overview,
            // Trainee Performance, Store Performance, Training Attempts, Mistake Analysis, AI Provider Performance),
            // each exportable with `?export=csv`. In THIS group, so administrators only: every attempt of every
            // trainee is visible here, and operation users, agents and trainees are refused by the gate itself,
            // not by a hidden link. Route names deliberately do not start with `ai-training`, so the sidebar's
            // AI Order Training entry does not light up for them.
            Route::get('/admin/ai-training-reports')
                ->action([TrainingReports\ReportsController::class, 'overview'])
                ->name('training-reports.overview'),
            Route::get('/admin/ai-training-reports/trainees')
                ->action([TrainingReports\ReportsController::class, 'trainees'])
                ->name('training-reports.trainees'),
            Route::get('/admin/ai-training-reports/trainee/{group:person|admin|operation}/{id:\d+}')
                ->action([TrainingReports\ReportsController::class, 'trainee'])
                ->name('training-reports.trainee'),
            Route::get('/admin/ai-training-reports/stores')
                ->action([TrainingReports\ReportsController::class, 'stores'])
                ->name('training-reports.stores'),
            Route::get('/admin/ai-training-reports/store/{store:\d+}')
                ->action([TrainingReports\ReportsController::class, 'store'])
                ->name('training-reports.store'),
            Route::get('/admin/ai-training-reports/attempts')
                ->action([TrainingReports\ReportsController::class, 'attempts'])
                ->name('training-reports.attempts'),
            // A training call recording (private file), streamed with range requests for seeking; `?download=1` as an
            // attachment. Administrators only, like every report.
            Route::get('/admin/ai-training-reports/recording/{recordingId:[0-9a-f]{32}}')
                ->action(TrainingReports\RecordingAction::class)
                ->name('training-reports.recording'),
            Route::get('/admin/ai-training-reports/mistakes')
                ->action([TrainingReports\ReportsController::class, 'mistakes'])
                ->name('training-reports.mistakes'),
            Route::get('/admin/ai-training-reports/providers')
                ->action([TrainingReports\ReportsController::class, 'providers'])
                ->name('training-reports.providers'),

            // OpenAI usage and vector-store inventory. Read-only, and deliberately absent from the
            // sidebar and every other page — it is an operator diagnostic reached by direct URL, not a
            // feature. Being inside this group is what makes it admin-only; there is no second gate.
            Route::get('/admin/openai-usage')
                ->action(Usage\IndexAction::class)
                ->name('ai.usage.index'),
            Route::post('/admin/openai-usage/sync')
                ->action(Usage\SyncAction::class)
                ->name('ai.usage.sync'),

            // Order58 Data Management: the three independent primary sync buttons plus the health check
            // and the read-only agents mirror. Every state-changing route is POST + CSRF and only enqueues
            // work — the paginated API calls and OpenAI indexing happen in the worker.
            Route::get('/admin/order58')
                ->action(Order58Data\Action::class)
                ->name('order58.index'),
            Route::post('/admin/order58/sync')
                ->action(Order58Data\SyncAction::class)
                ->name('order58.sync'),
            Route::post('/admin/order58/check')
                ->action(Order58Data\CheckConnectionAction::class)
                ->name('order58.check'),
            Route::get('/admin/order58/agents')
                ->action(Order58Agents\Action::class)
                ->name('order58.agents'),
            // Read-only Order58 rules report: raw source mirror + deduplicated canonical catalog summary.
            Route::get('/admin/order58/rules')
                ->action(RulesReport\Action::class)
                ->name('order58.rules'),
            // Everyday operational readiness view of materialized rule documents (the Browse-rules destination).
            Route::get('/admin/order58/rules/readiness')
                ->action(RulesReadiness\Action::class)
                ->name('order58.rules.readiness'),
            // Hidden, URL-only diagnostic view of the hidden Global/Common Rules base (not linked from any nav).
            Route::get('/admin/order58/rules/global')
                ->action(RulesGlobalBase\Action::class)
                ->name('order58.rules.global'),
            // The detailed, filterable per-rule listing (advanced/diagnostic — reachable by direct URL only).
            Route::get('/admin/order58/rules/list')
                ->action(RulesList\Action::class)
                ->name('order58.rules.list'),
            // The per-rule review detail page.
            Route::get('/admin/order58/rules/{ruleId:\d+}')
                ->action(RulesDetail\Action::class)
                ->name('order58.rules.detail'),
            // Admin classification review — each decision reconciles the searchable projection immediately.
            Route::post('/admin/order58/rules/review')
                ->action(RulesReview\Action::class)
                ->name('order58.rules.review'),
            Route::post('/admin/order58/stores/{storeId:\d+}/sync-knowledge')
                ->action(Order58Data\StoreKnowledgeSyncAction::class)
                ->name('order58.store.knowledge'),
            Route::post('/admin/order58/stores/{storeId:\d+}/rebuild')
                ->action(Order58Data\StoreRebuildAction::class)
                ->name('order58.store.rebuild'),

            // Admin store directory: full-width, searchable, alphabetised, filterable grid of every mirrored
            // store. The literal /stores route is declared after the {storeId} action routes above, but the
            // digit-constrained parameter means there is no overlap either way.
            Route::get('/admin/order58/stores')
                ->action(Order58Stores\Action::class)
                ->name('order58.stores'),
            Route::post('/admin/order58/stores/{storeId:\d+}/agent-access')
                ->action(Order58Stores\ToggleAgentAccessAction::class)
                ->name('order58.store.agent-access'),

            // Store chat: an alphabetical picker of chat-ready stores that opens the admin chat for one.
            Route::get('/admin/order58/store-chat')
                ->action(Order58StoreChat\Action::class)
                ->name('order58.store-chat'),

            // Store audio: the same picker, for uploading call recordings against a store. Every store
            // is a valid destination — unlike chat, transcribing a recording needs no knowledge base.
            // The card links on by route name, which is what keeps this page and Audio-to-Text from
            // naming each other's namespace.
            Route::get('/admin/order58/store-audio')
                ->action(Order58StoreAudio\Action::class)
                ->name('order58.store-audio'),

            // Manage Order58 Calls. The page itself contacts no provider; the call list is fetched only
            // when `?store=&load=1` is present, which is what its Load button submits. Sync writes rows
            // and returns — recordings are fetched by `kf:order58:import-recordings`, never in a request.
            Route::get('/admin/order58/calls')
                ->action(Order58Calls\Action::class)
                ->name('order58.calls'),
            // Orders. The sync is POST because it writes, and it runs **in the request** — there is no
            // worker behind this one, by design: the operator gets the real counts rather than a job id.
            Route::get('/admin/order58/orders')
                ->action(Order58Orders\Action::class)
                ->name('order58.orders'),
            // What one sync operation has got to. Read-only JSON, polled by the panel; it starts and
            // settles nothing.
            Route::post('/admin/order58/calls/sync')
                ->action(Order58Calls\SyncAction::class)
                ->name('order58.calls.sync'),
            Route::post('/admin/order58/calls/retry')
                ->action(Order58Calls\RetryAction::class)
                ->name('order58.calls.retry'),

            // Order58 Call Recordings. The same two steps as the page above — load a day's calls, pick
            // some — writing to the same tables and drained by the same worker. The one difference is
            // the batch's mode: these recordings are downloaded and nothing is transcribed, so the audio
            // becomes playable on the store's Audio to Text page and each channel offers its own
            // Transcribe action to somebody who has heard it.
            //
            // Its own slice rather than a flag on the one above, because the calls page's behaviour must
            // not move: every row it writes still takes the default mode.
            Route::get('/admin/order58/call-recordings')
                ->action(Order58CallRecordings\Action::class)
                ->name('order58.call-recordings'),
            Route::post('/admin/order58/call-recordings/download')
                ->action(Order58CallRecordings\DownloadAction::class)
                ->name('order58.call-recordings.download'),
            // One poll for the whole table: the page sends the call ids it is showing and gets them all
            // back at once, so a live page costs one request rather than one per row.
            Route::get('/admin/order58/call-recordings/status')
                ->action(Order58CallRecordings\StatusAction::class)
                ->name('order58.call-recordings.status'),
            // What was downloaded and when. Only DOWNLOAD_ONLY activity — the calls page has its own
            // history for the imports that were asked to be transcribed.
            /*
             * Case orders: the replacement for the Orders + Order Items pair.
             *
             * POST does the work in the request — the operator gets real counts rather than a job id,
             * the same arrangement the Orders sync above uses — and GET is what the panel polls while
             * that request is still in flight. There is deliberately no worker: the provider allows
             * one request a day, so a background retry could only either do nothing or breach that.
             */
            // Load Calls. A POST because it may START a global case order synchronisation, and a GET
            // that starts work is one a refresh repeats. It redirects straight back to the readable
            // address the listing has always had.
            Route::post('/admin/order58/call-recordings/load')
                ->action(Order58CallRecordings\LoadAction::class)
                ->name('order58.call-recordings.load'),
            Route::post('/admin/order58/case-orders/sync')
                ->action(Order58CaseOrders\SyncAction::class)
                ->name('order58.case-orders.sync'),
            Route::get('/admin/order58/case-orders/status')
                ->action(Order58CaseOrders\StatusAction::class)
                ->name('order58.case-orders.status'),
            /*
             * Case Orders — admin only, by placement in this group.
             *
             * Reachable from the Call Recordings page and deliberately absent from every sidebar, so
             * it never appears in the Agent or Operation navigation. Both are GETs that read: no
             * parameter starts a synchronisation.
             */
            Route::get('/admin/order58/case-orders')
                ->action(Order58CaseOrdersAdmin\Action::class)
                ->name('order58.case-orders'),
            // The pair is the identity: source_order_id is unique only within a store.
            Route::get('/admin/order58/case-orders/{sourceId:\d+}/{sourceOrderId:\d+}')
                ->action(Order58CaseOrdersAdmin\DetailAction::class)
                ->name('order58.case-orders.detail'),
            Route::get('/admin/order58/call-recordings/history')
                ->action(Order58CallRecordings\HistoryAction::class)
                ->name('order58.call-recordings.history'),
            Route::post('/admin/order58/call-recordings/retry')
                ->action(Order58CallRecordings\RetryAction::class)
                ->name('order58.call-recordings.retry'),
            // The same import history the calls page shows, across every store and paged. Nested under
            // /calls because it reads that feature's rows; a GET, so it cannot collide with the two
            // POSTs above.
            Route::get('/admin/order58/calls/history')
                ->action(Order58CallHistory\Action::class)
                ->name('order58.calls.history'),

            // Hidden, URL-only manual probe of the two external recording endpoints. Diagnostic only: it
            // reads and writes nothing, enqueues nothing, and is not linked from any navigation.
            Route::get('/admin/order58/test-recording-apis')
                ->action(Order58TestRecordingApis\Action::class)
                ->name('order58.test-recording-apis'),
            // The only route that hands back a file. Reached by clicking Download recording on the page
            // above; the diagnostic request itself never downloads anything.
            Route::get('/admin/order58/test-recording-apis/download')
                ->action(Order58TestRecordingApis\DownloadAction::class)
                ->name('order58.test-recording-apis.download'),

            // Separate, URL-only probe of the client's SEPARATED-CHANNEL recordings (mixed / caller /
            // callee). A new tool beside the one above rather than an extension of it: that page is in
            // production use and must not change.
            //
            // Caller and callee request formats are NOT yet confirmed by the client — the unknown is
            // isolated in ChannelRequestMapping and the page says so. Diagnostic only: reads and writes
            // nothing, enqueues nothing, and is not linked from any navigation.
            Route::get('/admin/order58/test-recording-channels')
                ->action(Order58TestRecordingChannels\Action::class)
                ->name('order58.test-recording-channels'),

            // Server-side ACCESS diagnostics for the recording host — a separate tool answering a
            // separate question from the page above. That one asks "is this recording usable?"; this
            // asks "can this server reach the host, and from which outbound address?", which is what an
            // IP allowlist question needs. Conflating a 404 with a blocked IP is the specific mistake
            // it exists to stop. URL-only, in no navigation; reads and writes nothing.
            Route::get('/admin/order58/recording-api-diagnostics')
                ->action(Order58RecordingApiDiagnostics\Action::class)
                ->name('order58.recording-api-diagnostics'),

            // Read-only viewer for the case-order endpoint: six fields per order and a player for each
            // call recording. It reuses the synchronisation's HTTP client and NOTHING else of it — no
            // run is claimed, nothing is staged, nothing is imported — so the daily Case Order sync
            // behaves exactly as it did before. URL-only, in no navigation.
            Route::get('/admin/order-api-viewer')
                ->action(Order58OrderApiViewer\Action::class)
                ->name('order58.order-api-viewer'),
            // The only route here that hands back audio. Takes a session id and a date, never a URL:
            // the address is rebuilt from constants, so this cannot be aimed at another host.
            Route::get('/admin/order-api-viewer/audio')
                ->action(Order58OrderApiViewer\AudioAction::class)
                ->name('order58.order-api-viewer.audio'),
            // The only route here that hands back a file. Also serves the page's Play button, inline.
            Route::get('/admin/order58/test-recording-channels/download')
                ->action(Order58TestRecordingChannels\DownloadAction::class)
                ->name('order58.test-recording-channels.download'),

            // Recent Calls: one configured store's latest 25 calls, each with its three recordings to
            // play or download and its receipt. The page itself contacts nobody; the list is fetched by
            // its Load Calls button, and a recording only when Play or Download is pressed. Reads only —
            // no row is written and no file kept. The store is checked against RecentCallsSettings.
            Route::get('/admin/order58/recent-calls')
                ->action(Order58RecentCalls\Action::class)
                ->name('order58.recent-calls'),
            Route::get('/admin/order58/recent-calls/list')
                ->action(Order58RecentCalls\ListAction::class)
                ->name('order58.recent-calls.list'),
            Route::get('/admin/order58/recent-calls/audio')
                ->action(Order58RecentCalls\AudioAction::class)
                ->name('order58.recent-calls.audio'),
            // The receipt of a listed call. Only an order the provider's latest-calls answer listed for that
            // store in this session is served; it then goes through the existing receipt page unchanged.
            Route::get('/admin/order58/recent-calls/receipt')
                ->action(Order58RecentCalls\ReceiptAction::class)
                ->name('order58.recent-calls.receipt'),

            // User Management: Order58 agents, operation users and trainees, and "Login as User". In this
            // group, so administrators only; the start is POST + CSRF and asks Order58 before switching.
            Route::get('/admin/users')
                ->action(UserManagement\IndexAction::class)
                ->name('admin.users'),
            Route::post('/admin/users/{adminId:\d{1,18}}/impersonate')
                ->action(UserManagement\StartAction::class)
                ->name('admin.users.impersonate'),
            // Sync Users: runs the existing Order58 agents sync now, in the request (POST + CSRF; called with
            // fetch, JSON outcome). No queued job.
            Route::post('/admin/users/sync')
                ->action(UserManagement\SyncUsersAction::class)
                ->name('admin.users.sync'),

            // Dedicated Admin Rule Chat against the hidden global-rules knowledge base (not store chat).
            Route::get('/admin/rule-chat')
                ->action(AdminRuleChat\Index\Action::class)
                ->name('admin.rule-chat.index'),
            Route::post('/admin/rule-chat')
                ->action(AdminRuleChat\Start\Action::class)
                ->name('admin.rule-chat.start'),
            Route::get('/admin/rule-chat/history')
                ->action(AdminRuleChat\History\Action::class)
                ->name('admin.rule-chat.history'),
            // Read-only: the indexed global rules this Rule Chat can actually search.
            Route::get('/admin/rule-chat/rules')
                ->action(Chat\Sources\RuleChatRulesAction::class)
                ->name('admin.rule-chat.sources.rules'),
            Route::get('/admin/rule-chat/{conversationId:\d+}')
                ->action(AdminRuleChat\Show\Action::class)
                ->name('admin.rule-chat.show'),
            Route::post('/admin/rule-chat/{conversationId:\d+}')
                ->action(AdminRuleChat\Ask\Action::class)
                ->name('admin.rule-chat.ask'),
            Route::get('/admin/rule-chat/{conversationId:\d+}/messages/{messageId:\d+}/source/{documentId:\d+}')
                ->action(AdminRuleChat\ShowSource\Action::class)
                ->name('admin.rule-chat.message.source'),
            Route::post('/admin/rule-chat/{conversationId:\d+}/messages/{messageId:\d+}/edit')
                ->action(AdminRuleChat\EditMessage\Action::class)
                ->name('admin.rule-chat.message.edit'),
            Route::post('/admin/rule-chat/{conversationId:\d+}/messages/{messageId:\d+}/regenerate')
                ->action(AdminRuleChat\RegenerateMessage\Action::class)
                ->name('admin.rule-chat.message.regenerate'),
            Route::post('/admin/rule-chat/{conversationId:\d+}/messages/{messageId:\d+}/score')
                ->action(AdminRuleChat\ScoreMessage\Action::class)
                ->name('admin.rule-chat.message.score'),
            Route::post('/admin/rule-chat/{conversationId:\d+}/messages/{messageId:\d+}/dismiss-score')
                ->action(AdminRuleChat\ScoreMessage\DismissAction::class)
                ->name('admin.rule-chat.message.score.dismiss'),

            // Audio to Text. Behind the administrator gate like everything else in this group, and for a
            // specific reason: transcription costs ~94 seconds of a CPU core and 834 MB, so an anonymous
            // visitor must not be able to spend the machine. The upload request itself only validates and
            // queues — ffmpeg, whisper.cpp and the diarizer all run in `kf:audio:worker`.
            // No longer an upload form: every conversion belongs to a store, so this address now
            // redirects to the picker. GET only — the store-less POST is gone, because an upload that
            // cannot name a store would have to invent one.
            Route::get('/audio-to-text')
                ->action(AudioToText\Action::class)
                ->name(AudioToTextRoute::PAGE),

            // The one global transcription setting, saved from this surface's own picker so that saving
            // returns the operator here. The setting itself is shared; only the redirect differs.
            Route::post('/order-testing/settings/default-provider')
                ->action(AudioToText\Settings\OrderTestingDefaultProviderAction::class)
                ->name('order-testing.settings.default-provider'),
            // One store's audio: the upload form and that store's own history. The store id lives in
            // the URL because that is the only place it may come from — a posted store id would let
            // one store's page write a conversation onto another store's history.
            Route::methods([Method::GET, Method::POST], '/audio-to-text/store/{sourceId:\d+}')
                ->action(AudioToText\Job\Store\Action::class)
                ->name(AudioToTextRoute::STORE),
            // What is still being downloaded for this store, read through the shared seam. One request
            // for the whole page, asked only while something is outstanding, and answered in counts
            // rather than in markup — a recording that has landed needs a player the browser cannot
            // build, so the page reloads once instead of assembling one.
            Route::get('/audio-to-text/store/{sourceId:\d+}/arriving')
                ->action(AudioToText\Job\Store\ArrivingAction::class)
                ->name(AudioToTextRoute::STORE_ARRIVING),
            // The data behind one row of that page. A row is an order, not an upload, so these are
            // addressed by the group key rather than by a conversation — the Original Transcript modal
            // shows a tab per recording of the call, and the Generate modal offers one choice per
            // recording. Both resolve through `StoreGroupFinder`, which puts the store predicate in the
            // query itself: a key naming another store's conversation matches nothing and answers 404,
            // indistinguishably from a key that never existed.
            //
            // The pattern only keeps obvious rubbish out of the action; `GroupKey::fromInput()` is what
            // decides whether the value is a key this application could have issued.
            Route::get(
                '/audio-to-text/store/{sourceId:\d+}/group/{groupKey:(?:order|conversation):[0-9a-f]{1,32}}/transcripts',
            )
                ->action(AudioToText\Job\Store\Group\TranscriptsAction::class)
                ->name(AudioToTextRoute::STORE_GROUP_TRANSCRIPTS),
            Route::get(
                '/audio-to-text/store/{sourceId:\d+}/group/{groupKey:(?:order|conversation):[0-9a-f]{1,32}}/tts-options',
            )
                ->action(AudioToText\Job\Store\Group\TtsOptionsAction::class)
                ->name(AudioToTextRoute::STORE_GROUP_TTS_OPTIONS),
            // Manage Audio: what the order holds, and the replacement upload. The POST is a file
            // upload like any other on this page, so it carries the same CSRF middleware and the same
            // validator — see ReplaceAction, which adds no storage or validation of its own.
            Route::get(
                '/audio-to-text/store/{sourceId:\d+}/group/{groupKey:(?:order|conversation):[0-9a-f]{1,32}}/recordings',
            )
                ->action(AudioToText\Job\Store\Group\RecordingsAction::class)
                ->name(AudioToTextRoute::STORE_GROUP_RECORDINGS),
            Route::post(
                '/audio-to-text/store/{sourceId:\d+}/group/{groupKey:(?:order|conversation):[0-9a-f]{1,32}}/replace',
            )
                ->action(AudioToText\Job\Store\Group\ReplaceAction::class)
                ->name(AudioToTextRoute::STORE_GROUP_REPLACE),
            // One logical conversion. Declared before /job/{publicId} for the same reason /jobs is:
            // the literal segment must not be read as an id.
            Route::get('/audio-to-text/conversion/{publicId:[0-9a-f]{32}}')
                ->action(AudioToText\Job\Conversion\Action::class)
                ->name(AudioToTextRoute::CONVERSION),
            // Clean AI training audio for one call. Addressed by the conversion because a Customer +
            // Agent pair is one call and both sides belong on one page; the actions below are addressed
            // by the job, which is what a rendition and its file hang off.
            Route::get('/audio-to-text/conversion/{publicId:[0-9a-f]{32}}/ai-audio')
                ->action(AudioToText\Conversion\AiAudio\Action::class)
                ->name(AudioToTextRoute::CONVERSION_AI_AUDIO),
            // Declared before the /job/{publicId} routes so the literal segment is unambiguous.
            Route::get('/audio-to-text/jobs')
                ->action(AudioToText\Job\Index\Action::class)
                ->name(AudioToTextRoute::JOBS),



            // The global default transcription provider. POST only — there is no page here; the form
            // lives on /admin/order58/store-audio, which addresses this by route name, and this
            // redirects straight back there. Owned by this module because the rules about which
            // providers exist and which are configured are this module's to enforce.
            Route::post('/audio-to-text/settings/default-provider')
                ->action(AudioToText\Settings\DefaultProviderAction::class)
                ->name(AudioToTextRoute::SETTINGS_DEFAULT_PROVIDER),
        ),

    // ----------------------------------------------------------------------------------------------
    // Order Testing, which TWO realms may use.
    //
    // Administrators reach it as they always have, and Order58 `operation` users reach it after signing
    // in at /agent/login. RequireOrderTestingAccessMiddleware admits both and refuses everyone else: an
    // administrator is re-loaded from `admin_users` on every request exactly as RequireAdminMiddleware
    // does, and an operation user has their role and status re-read from the `order58_agents` mirror on
    // every request, so revocation lands on the next click rather than at session expiry.
    //
    // The audio routes below are here because the store page drives them — play a recording, read a
    // transcript, correct one, replace audio, request TTS. They are the SAME routes the Audio-to-Text
    // module uses, addressed only by `{publicId}`, so the middleware additionally proves that the job
    // belongs to a real mirrored store AND a real mirrored order before an operation request may touch
    // it. Knowing an id is not permission.
    //
    // Deliberately NOT here: `/audio-to-text` itself, its job list, its own store pages, and
    // `order-testing.settings.default-provider` — that last one writes the single row that sets the
    // server-wide default transcription provider for every transcription in the application, which is
    // system administration wearing an Order Testing button. It stays with the administrators.
    // ----------------------------------------------------------------------------------------------
    Group::create()
        ->middleware(RequireOrderTestingAccessMiddleware::class)
        ->middleware(DomainExceptionMiddleware::class)
        ->routes(
            // ---------------------------------------------------------------------------------------
            // Order Testing: a second administrative surface over the same recordings.
            //
            // Its own routes, actions and template, so its columns, wording and workflow can change
            // without touching the page above. What it does NOT duplicate is the audio itself — the
            // conversations, jobs, transcripts, renditions, workers and storage are the ones the
            // Audio-to-Text module already owns, read through the same services.
            //
            // The split below is the one that matters. STORE-scoped and GROUP-scoped addresses are
            // Order Testing's own, because a transcript opened or a replacement posted from this page
            // has to come back to this page. JOB-scoped addresses — status, original file, AI audio,
            // generation, the whole review surface — are deliberately NOT repeated: they are addressed
            // by a job's public id, several of them serve files, and a second copy would be a second
            // thing to keep correct.
            // ---------------------------------------------------------------------------------------
            // The store picker, inherited whole from the audio one: the same search, source filters,
            // alphabet index, cards and per-channel counts, over the same store directory. Only its
            // template differs, and only so its cards link on to the store page below.
            Route::get('/order-testing')
                ->action(Order58StoreAudio\OrderTestingAction::class)
                ->name(OrderTestingRoute::PAGE),

            // Same shape as the audio store page: GET renders, POST uploads. The store id lives in the
            // URL for the same reason it does there — a posted store id would let one store's page
            // write a conversation onto another store's history.
            Route::methods([Method::GET, Method::POST], '/order-testing/store/{sourceId:\d+}')
                ->action(OrderTesting\StoreAction::class)
                ->name(OrderTestingRoute::STORE),

            // The audio page's own action, mounted here too: it reads what is still downloading for a
            // store and generates no URLs, so there is nothing in it that could send a reader to the
            // other surface.
            Route::get('/order-testing/store/{sourceId:\d+}/arriving')
                ->action(AudioToText\Job\Store\ArrivingAction::class)
                ->name(OrderTestingRoute::STORE_ARRIVING),

            // Group-scoped reads, reused unchanged: neither generates a store- or group-scoped URL, so
            // both answer identically whichever surface asked.
            Route::get(
                '/order-testing/store/{sourceId:\d+}/group/{groupKey:(?:order|conversation):[0-9a-f]{1,32}}/transcripts',
            )
                ->action(AudioToText\Job\Store\Group\TranscriptsAction::class)
                ->name(OrderTestingRoute::STORE_GROUP_TRANSCRIPTS),
            Route::get(
                '/order-testing/store/{sourceId:\d+}/group/{groupKey:(?:order|conversation):[0-9a-f]{1,32}}/tts-options',
            )
                ->action(AudioToText\Job\Store\Group\TtsOptionsAction::class)
                ->name(OrderTestingRoute::STORE_GROUP_TTS_OPTIONS),

            // Manage Audio is the one that could not be reused as it stands: it tells the dialog where
            // to post a replacement, and that has to be the address below rather than the audio page's.
            // The subclass overrides that one route and inherits everything else.
            Route::get(
                '/order-testing/store/{sourceId:\d+}/group/{groupKey:(?:order|conversation):[0-9a-f]{1,32}}/recordings',
            )
                ->action(OrderTesting\RecordingsAction::class)
                ->name(OrderTestingRoute::STORE_GROUP_RECORDINGS),

            // The replacement upload itself answers JSON and generates no page URL, so the audio page's
            // action serves both surfaces.
            Route::post(
                '/order-testing/store/{sourceId:\d+}/group/{groupKey:(?:order|conversation):[0-9a-f]{1,32}}/replace',
            )
                ->action(AudioToText\Job\Store\Group\ReplaceAction::class)
                ->name(OrderTestingRoute::STORE_GROUP_REPLACE),

            // ---------------------------------------------------------------------------------------
            // The demo-order half, served by the App\OrderTesting module.
            //
            // POST, not a link: clicking Demo URL writes who is testing before the browser leaves for
            // Order58, and who that is can only be known here. A GET that wrote a row would also be
            // triggerable by any page that could make this browser issue a request.
            // Takes no input but the CSRF token: there is nothing to pass, which is also why it can
            // call the importer service directly instead of building a shell command.
            Route::post('/order-testing/sync-demo-orders')
                ->action(OrderTestingModule\Sync\Action::class)
                ->name(OrderTestingRoute::SYNC_DEMO_ORDERS),
            Route::post('/order-testing/store/{sourceId:\d+}/demo-url')
                ->action(OrderTestingModule\DemoUrl\Action::class)
                ->name(OrderTestingRoute::DEMO_URL),

            // The orders a trainee produced from one call, and one of them beside the original.
            //
            // The ids in these paths are Order58's own source and demo order numbers, which the store
            // page already prints in plain sight — not local row ids. There is nothing to hide behind a
            // public id, and every lookup is bounded by all the ids in the path, so changing one
            // reaches another merchant's data no more than inventing one does.
            // ---------------------------------------------------------------------------------------
            // Practice Orders: the same source orders, recordings and demo results as Order Testing,
            // with a training topic attached. Administrators and operation users both reach it, which
            // is why it is in this group rather than the administrators' one.
            //
            // Its group- and job-scoped endpoints are deliberately absent: the page renders the Order
            // Testing template, whose dialogs address those by the names already mounted above. Both
            // realms that reach this page reach those too, so a second copy answering identically
            // would be four more things to keep in step.
            // ---------------------------------------------------------------------------------------
            Route::get('/practice-orders')
                ->action(Order58StoreAudio\PracticeOrdersAction::class)
                ->name('practice-orders'),
            Route::methods([Method::GET, Method::POST], '/practice-orders/store/{sourceId:\d+}')
                ->action(PracticeOrdersSurface\StoreAction::class)
                ->name('practice-orders.store'),

            // ---------------------------------------------------------------------------------------
            // Topic Management: the training topics a practice order can be assigned to.
            //
            // Administrators and operation users, and here is the whole of that rule: these routes sit
            // in this group, whose gate admits exactly those two realms and sends a signed-in agent to
            // their own area. Moved here from the administrators' group on 5 November 2026, when
            // operation users were given topic curation as well as assignment. The paths keep their
            // `/admin/` prefix and their names, so every link, form and bookmark still resolves.
            // ---------------------------------------------------------------------------------------
            Route::get('/admin/topics')
                ->action(Practice\Topics\Action::class)
                ->name('practice.topics'),
            Route::post('/admin/topics')
                ->action(Practice\Topics\StoreAction::class)
                ->name('practice.topics.store'),
            Route::post('/admin/topics/{id:\d+}')
                ->action(Practice\Topics\UpdateAction::class)
                ->name('practice.topics.update'),
            Route::post('/admin/topics/{id:\d+}/status')
                ->action(Practice\Topics\StatusAction::class)
                ->name('practice.topics.status'),
            // Delete, which keeps the row and every assignment made under it. See TopicService::delete().
            Route::post('/admin/topics/{id:\d+}/delete')
                ->action(Practice\Topics\DeleteAction::class)
                ->name('practice.topics.delete'),

            // Assigning a topic. The store id is in the path because that is the only place it may
            // come from — a posted store id would let one store's page write onto another's orders.
            // Topic assignment lives with Order Testing, where recordings are managed — not with
            // Practice Orders, which is where training content is used. Moving the addresses as well
            // as the buttons is the point: a control removed from a page whose endpoint still answers
            // is a permission still granted, just harder to find.
            // The conversation fragment, read-only, for the Practice Orders view. The editing surfaces
            // keep the audio module's own address; this one answers with no per-turn edit URLs, so the
            // dialog on a viewing page builds no edit form at all.
            Route::get('/practice-orders/job/{publicId:[0-9a-f]{32}}/review/fragment')
                ->action(AudioToText\Job\Review\Fragment\ReadOnlyAction::class)
                ->name('practice-orders.job.review.fragment'),
            Route::post('/order-testing/store/{sourceId:\d+}/topic')
                ->action(Practice\Assign\AssignAction::class)
                ->name(OrderTestingRoute::TOPIC_ASSIGN),
            Route::post('/order-testing/store/{sourceId:\d+}/topic/bulk')
                ->action(Practice\Assign\BulkAssignAction::class)
                ->name(OrderTestingRoute::TOPIC_BULK),
            // Marking one source order as checked over, and taking that back. In this group, so the
            // same gate that decides who may see an order decides who may verify one; the action then
            // checks the order really belongs to the store in the path before writing anything.
            Route::post('/order-testing/store/{sourceId:\d+}/order/{sourceOrderId:\d+}/verification')
                ->action(OrderTestingModule\Verification\Action::class)
                ->name(OrderTestingRoute::VERIFICATION),

            // What agents listened to. Read-only, and in this group rather than a new one: the page
            // that opens them admits administrators and operation users alike, and giving the reports
            // their own gate would be a second answer to a question already settled here.
            Route::get('/order-testing/store/{sourceId:\d+}/agent-playback')
                ->action(OrderTestingModule\Playback\SummaryAction::class)
                ->name(OrderTestingRoute::PLAYBACK_SUMMARY),
            Route::get('/order-testing/store/{sourceId:\d+}/agent-playback/{agentId:\d+}')
                ->action(OrderTestingModule\Playback\HistoryAction::class)
                ->name(OrderTestingRoute::PLAYBACK_HISTORY),
            // The "View (N)" destination: the practice history, grouped by who practised.
            Route::get('/order-testing/store/{sourceId:\d+}/order/{sourceOrderId:\d+}/demo-orders')
                ->action(OrderTestingModule\PracticeAttempts\Action::class)
                ->name(OrderTestingRoute::DEMO_ORDERS),

            // One practitioner's tries. The realm is in the path because a practitioner is
            // `(realm, id)` — two realms number their users separately, and an address carrying
            // only the number would resolve to whichever row the query happened to find.
            Route::get(
                '/order-testing/store/{sourceId:\d+}/order/{sourceOrderId:\d+}'
                    . '/demo-orders/tries/{realm:[A-Z]+}/{actorId:\d+}',
            )
                ->action(OrderTestingModule\PractitionerTries\Action::class)
                ->name(OrderTestingRoute::DEMO_ORDERS_TRIES),

            // The flat list it used to open, kept and reachable from that page's own toolbar.
            Route::get('/order-testing/store/{sourceId:\d+}/order/{sourceOrderId:\d+}/demo-orders/all')
                ->action(OrderTestingModule\DemoOrders\Action::class)
                ->name(OrderTestingRoute::DEMO_ORDERS_ALL),
            Route::get(
                '/order-testing/store/{sourceId:\d+}/order/{sourceOrderId:\d+}/demo/{demoOrderId:\d+}',
            )
                ->action(OrderTestingModule\Compare\Action::class)
                ->name(OrderTestingRoute::DEMO_COMPARE),

            // The same demo order as a printable receipt. Same group, so the same access rule and the
            // same three-id lookup guard it; nothing about who may read a demo order changes here.
            Route::get(
                '/order-testing/store/{sourceId:\d+}/order/{sourceOrderId:\d+}/demo/{demoOrderId:\d+}/receipt',
            )
                ->action(OrderTestingModule\Receipt\Action::class)
                ->name(OrderTestingRoute::DEMO_RECEIPT),

            // The ORIGINAL order's receipt, fetched from Order58 and streamed back as an image.
            //
            // Same group, so the same access rule: administrators and operations users, agents
            // refused. The action looks the order up by `(store, order)` before it calls anything, so
            // an edited URL cannot fetch another merchant's receipt — and the provider's token never
            // leaves the server.
            Route::get('/order-testing/store/{sourceId:\d+}/order/{sourceOrderId:\d+}/receipt')
                ->action(Order58Receipt\Action::class)
                ->name(OrderTestingRoute::ORDER_RECEIPT),

            // One Case Order call recording, streamed from the provider when Play or Download is
            // pressed and kept nowhere. Same group, so the same access rule; the action requires the
            // store, the order and the recording to belong together, so an edited id serves nothing,
            // and the provider's URL — which holds a customer's phone number — never reaches the page.
            Route::get(
                '/order-testing/store/{sourceId:\d+}/order/{sourceOrderId:\d+}/recording/{recordingId:\d+}',
            )
                ->action(Order58RecordingAudio\Action::class)
                ->name(OrderTestingRoute::ORDER_RECORDING),

            // The 32-hex constraint rejects a malformed id before any action runs, and keeps job URLs
            // non-enumerable: the internal database id never appears in a URL.
            Route::get('/audio-to-text/job/{publicId:[0-9a-f]{32}}')
                ->action(AudioToText\Job\Action::class)
                ->name(AudioToTextRoute::JOB),
            Route::get('/audio-to-text/job/{publicId:[0-9a-f]{32}}/status')
                ->action(AudioToText\Job\Status\Action::class)
                ->name(AudioToTextRoute::JOB_STATUS),

            // Asks for the transcript of one recording that was downloaded without one. A POST because
            // it changes state, and it changes exactly one row — a call's three channels are three
            // separate recordings and each is asked for on its own.
            Route::post('/audio-to-text/job/{publicId:[0-9a-f]{32}}/transcribe')
                ->action(AudioToText\Job\Transcribe\Action::class)
                ->name(AudioToTextRoute::JOB_TRANSCRIBE),
            Route::get('/audio-to-text/job/{publicId:[0-9a-f]{32}}/download')
                ->action(AudioToText\Job\Download\Action::class)
                ->name(AudioToTextRoute::JOB_DOWNLOAD),

            // AI training audio. POST only for the generation, because it spends money: it carries CSRF
            // and the transcript digest the page was rendered from, so a stale tab buys nothing. The
            // action enqueues and returns — no provider is contacted in a web request, and
            // `WebTierCannotRunWhisperTest` makes that structural rather than a convention.
            Route::post('/audio-to-text/job/{publicId:[0-9a-f]{32}}/ai-audio/generate')
                ->action(AudioToText\Job\AiAudio\Generate\Action::class)
                ->name(AudioToTextRoute::JOB_AI_AUDIO_GENERATE),

            // The generated file itself, the only route in this application that streams audio. Behind
            // the same administrator gate as everything else in this group.
            Route::get('/audio-to-text/job/{publicId:[0-9a-f]{32}}/ai-audio/file')
                ->action(AudioToText\Job\AiAudio\File\Action::class)
                ->name(AudioToTextRoute::JOB_AI_AUDIO_FILE),

            // The conversation on its own, and where every View link in the conversions list points.
            // A job with nothing to read — still queued, failed, or never speaker-separated — is
            // redirected to the detail page above rather than 404'd, because that page explains why.
            Route::get('/audio-to-text/job/{publicId:[0-9a-f]{32}}/conversation')
                ->action(AudioToText\Job\Conversation\Action::class)
                ->name(AudioToTextRoute::JOB_CONVERSATION),

            // The machine's own conversation, read-only and permanent. Unlike the route above it never
            // follows the corrections — the two exist so a reader can compare them.
            Route::get('/audio-to-text/job/{publicId:[0-9a-f]{32}}/original')
                ->action(AudioToText\Job\Original\Action::class)
                ->name(AudioToTextRoute::JOB_ORIGINAL),

            // The uploaded recording itself, streamed so the AI audio page can play it beside the
            // reading made from it. Resolves its path through `QueuedAudioStorage::retainedPathFor()`,
            // which re-validates the stored `source.<ext>` name, so this route composes no path of its
            // own. Behind the same administrator gate as everything else in this group.
            Route::get('/audio-to-text/job/{publicId:[0-9a-f]{32}}/original/file')
                ->action(AudioToText\Job\Original\File\Action::class)
                ->name(AudioToTextRoute::JOB_ORIGINAL_FILE),

            // Speaker correction. One route per operation rather than one endpoint dispatching on a
            // field, so the route, the audited operation and the button pressed all say the same thing.
            // Every POST carries the `review_count` its page was rendered from; the service compares it
            // in the same statement that writes, so a stale tab loses rather than overwrites.
            Route::get('/audio-to-text/job/{publicId:[0-9a-f]{32}}/review')
                ->action(AudioToText\Job\Review\Action::class)
                ->name(AudioToTextRoute::JOB_REVIEW),

            // The same state the page above renders, as data, for the store page's Details modal. GET
            // only and it writes nothing: the corrections it offers post to the routes below, so there
            // is exactly one way to change a transcript however it was opened.
            Route::get('/audio-to-text/job/{publicId:[0-9a-f]{32}}/review/fragment')
                ->action(AudioToText\Job\Review\Fragment\Action::class)
                ->name(AudioToTextRoute::JOB_REVIEW_FRAGMENT),

            // The revision trail for one recording, rendered by the partial the page renders inline.
            Route::get('/audio-to-text/job/{publicId:[0-9a-f]{32}}/review/history')
                ->action(AudioToText\Job\Review\History\Action::class)
                ->name(AudioToTextRoute::JOB_REVIEW_HISTORY),
            Route::post('/audio-to-text/job/{publicId:[0-9a-f]{32}}/review/turn/{index:\d+}/move')
                ->action(AudioToText\Job\Review\Move\Action::class)
                ->name(AudioToTextRoute::JOB_REVIEW_MOVE),

            // Whole turn or a selection inside one. Composed server-side from split/move/merge in a
            // single transaction, so the browser never holds a turn index across a mutation.
            Route::post('/audio-to-text/job/{publicId:[0-9a-f]{32}}/review/turn/{index:\d+}/move-text')
                ->action(AudioToText\Job\Review\MoveText\Action::class)
                ->name(AudioToTextRoute::JOB_REVIEW_MOVE_TEXT),
            Route::post('/audio-to-text/job/{publicId:[0-9a-f]{32}}/review/turn/{index:\d+}/split')
                ->action(AudioToText\Job\Review\Split\Action::class)
                ->name(AudioToTextRoute::JOB_REVIEW_SPLIT),
            Route::post('/audio-to-text/job/{publicId:[0-9a-f]{32}}/review/turn/{index:\d+}/merge')
                ->action(AudioToText\Job\Review\Merge\Action::class)
                ->name(AudioToTextRoute::JOB_REVIEW_MERGE),
            Route::post('/audio-to-text/job/{publicId:[0-9a-f]{32}}/review/turn/{index:\d+}/text')
                ->action(AudioToText\Job\Review\Text\Action::class)
                ->name(AudioToTextRoute::JOB_REVIEW_TEXT),
            Route::post('/audio-to-text/job/{publicId:[0-9a-f]{32}}/review/confirm')
                ->action(AudioToText\Job\Review\Confirm\Action::class)
                ->name(AudioToTextRoute::JOB_REVIEW_CONFIRM),
            Route::post('/audio-to-text/job/{publicId:[0-9a-f]{32}}/review/revert')
                ->action(AudioToText\Job\Review\Revert\Action::class)
                ->name(AudioToTextRoute::JOB_REVIEW_REVERT),

            // AI Order Training (Phase 1): the order list, the preparation page and the three syncs. The
            // Original Order sync runs inside its `run` POST; the status GET is the dialog's progress poll.
            // Administrators and operation users, through this group's gate; agents have their own
            // read-only mount below. The Original Order sync is the only new write to Order58 data.
            Route::get('/ai-training')
                ->action(Training\IndexAction::class)
                ->name('ai-training'),
            Route::get('/ai-training/order/{source:original|case}/{sourceId:\d+}/{orderId:\d+}')
                ->action(Training\PrepareAction::class)
                ->name('ai-training.order'),
            Route::post('/ai-training/order/{source:original|case}/{sourceId:\d+}/{orderId:\d+}/practice')
                ->action(Training\PracticeOrderAction::class)
                ->name('ai-training.order.practice'),
            Route::post('/ai-training/sync')
                ->action(Training\SyncStartAction::class)
                ->name('ai-training.sync.start'),
            Route::get('/ai-training/sync/{jobId:\d+}')
                ->action(Training\SyncStatusAction::class)
                ->name('ai-training.sync.status'),
            Route::post('/ai-training/sync/{jobId:\d+}/run')
                ->action(Training\SyncRunAction::class)
                ->name('ai-training.sync.run'),
            // The EXISTING Case Order sync actions, mounted a second time behind this group's gate so an
            // operation user can press Sync from AI Order Training. The administrator-only addresses
            // above are untouched and keep their own gate; the service, its claim and the provider's
            // limits are the same object either way.
            Route::post('/ai-training/case-orders/sync')
                ->action(Order58CaseOrders\SyncAction::class)
                ->name('ai-training.case-orders.sync'),
            Route::get('/ai-training/case-orders/status')
                ->action(Order58CaseOrders\StatusAction::class)
                ->name('ai-training.case-orders.status'),
            // Setting AI Tool: the signed-in person's AI voice provider for their NEXT trainings.
            Route::post('/ai-training/settings')
                ->action(Training\ProviderSettingsAction::class)
                ->name('ai-training.settings'),
            // AI Order Training (Phase 2): the training session, its voice call, Practice Order, Finish and results.
            Route::post('/ai-training/order/{source:original|case}/{sourceId:\d+}/{orderId:\d+}/train')
                ->action([Training\SessionController::class, 'start'])
                ->name('ai-training.order.train'),
            Route::get('/ai-training/order/{source:original|case}/{sourceId:\d+}/{orderId:\d+}/results')
                ->action([Training\ResultsController::class, 'list'])
                ->name('ai-training.results'),
            Route::get('/ai-training/attempt/{attemptId:[0-9a-f]{32}}/result')
                ->action([Training\ResultsController::class, 'detail'])
                ->name('ai-training.result'),
            Route::get('/ai-training/attempt/{attemptId:[0-9a-f]{32}}/receipt')
                ->action([Training\ResultsController::class, 'receipt'])
                ->name('ai-training.result.receipt'),
            Route::get('/ai-training/session/{attemptId:[0-9a-f]{32}}')
                ->action([Training\SessionController::class, 'page'])
                ->name('ai-training.session'),
            Route::post('/ai-training/session/{attemptId:[0-9a-f]{32}}/connect')
                ->action([Training\SessionController::class, 'connect'])
                ->name('ai-training.session.connect'),
            Route::post('/ai-training/session/{attemptId:[0-9a-f]{32}}/tool')
                ->action([Training\SessionController::class, 'tool'])
                ->name('ai-training.session.tool'),
            Route::post('/ai-training/session/{attemptId:[0-9a-f]{32}}/call-done')
                ->action([Training\SessionController::class, 'callDone'])
                ->name('ai-training.session.call-done'),
            Route::post('/ai-training/session/{attemptId:[0-9a-f]{32}}/practice')
                ->action([Training\SessionController::class, 'practice'])
                ->name('ai-training.session.practice'),
            Route::post('/ai-training/session/{attemptId:[0-9a-f]{32}}/finish')
                ->action([Training\SessionController::class, 'finish'])
                ->name('ai-training.session.finish'),
            Route::post('/ai-training/session/{attemptId:[0-9a-f]{32}}/cancel')
                ->action([Training\SessionController::class, 'cancel'])
                ->name('ai-training.session.cancel'),
            // The floating panel's light check (file names only; see SessionController::status).
            Route::get('/ai-training/session/{attemptId:[0-9a-f]{32}}/status')
                ->action([Training\SessionController::class, 'status'])
                ->name('ai-training.session.status'),
            Route::post('/ai-training/session/{attemptId:[0-9a-f]{32}}/heartbeat')
                ->action([Training\SessionController::class, 'heartbeat'])
                ->name('ai-training.session.heartbeat'),
        ),


    // Signing out of an Order58 session, whichever role holds it. Its own group because the agent gate
    // admits only agents and the Order Testing gate only operation users and administrators — and a user
    // whose role was revoked mid-session must still be able to end that session.
    Group::create()
        ->middleware(RequireOrder58SessionMiddleware::class)
        ->middleware(DomainExceptionMiddleware::class)
        ->routes(
            Route::post('/agent/logout')
                ->action(AgentLogout\Action::class)
                ->name('agent.logout'),
        ),

    // AI Order Training, agent mount: the listing, a training session with its voice call, Practice Order,
    // Finish and the person's own results. Eligible stores only (the listing filters with the same
    // predicate this group's gate applies to `sourceId`), and no sync routes at all.
    //
    // Its own group so that two Order58 roles can reach it — agents, as before, and trainees, for whom
    // it is the whole application. RequireAiTrainingAccessMiddleware re-reads the role from the mirror on
    // every request, scopes the store and sets the actor, exactly as the practice gate did for these
    // routes. Trainees are refused by every other gate: the agent group, the practice group, Order
    // Testing and the administrator group all send them back here.
    // DomainExceptionMiddleware first, so it wraps the gate: the gate's out-of-scope 404 must be answered
    // as a 404, exactly as when these routes sat inside the agent group.
    Group::create()
        ->middleware(DomainExceptionMiddleware::class)
        ->middleware(RequireAiTrainingAccessMiddleware::class)
        ->routes(
            Route::get('/agent/ai-training')
                ->action(Training\AgentIndexAction::class)
                ->name('agent.ai-training'),
            Route::get('/agent/ai-training/order/{source:original|case}/{sourceId:\d+}/{orderId:\d+}')
                ->action(Training\AgentPrepareAction::class)
                ->name('agent.ai-training.order'),
            Route::post(
                '/agent/ai-training/order/{source:original|case}/{sourceId:\d+}/{orderId:\d+}/practice',
            )
                ->action(Training\AgentPracticeOrderAction::class)
                ->name('agent.ai-training.order.practice'),
            // Setting AI Tool: the signed-in person's AI voice provider for their NEXT trainings.
            Route::post('/agent/ai-training/settings')
                ->action(Training\ProviderSettingsAction::class)
                ->name('agent.ai-training.settings'),
            // AI Order Training (Phase 2): the training session, its voice call, Practice Order, Finish and results.
            Route::post('/agent/ai-training/order/{source:original|case}/{sourceId:\d+}/{orderId:\d+}/train')
                ->action([Training\SessionController::class, 'start'])
                ->name('agent.ai-training.order.train'),
            Route::get('/agent/ai-training/order/{source:original|case}/{sourceId:\d+}/{orderId:\d+}/results')
                ->action([Training\ResultsController::class, 'list'])
                ->name('agent.ai-training.results'),
            Route::get('/agent/ai-training/attempt/{attemptId:[0-9a-f]{32}}/result')
                ->action([Training\ResultsController::class, 'detail'])
                ->name('agent.ai-training.result'),
            // Testing Results: the reader's own completed trainings, grouped by order, with the Average Call Time.
            Route::get('/agent/ai-training/testing-results')
                ->action([Training\ResultsController::class, 'testing'])
                ->name('agent.ai-training.testing-results'),
            // Last Order Result (kept for old links): the reader's own most recently completed training.
            Route::get('/agent/ai-training/last-result')
                ->action([Training\ResultsController::class, 'last'])
                ->name('agent.ai-training.last-result'),
            Route::get('/agent/ai-training/attempt/{attemptId:[0-9a-f]{32}}/receipt')
                ->action([Training\ResultsController::class, 'receipt'])
                ->name('agent.ai-training.result.receipt'),
            Route::get('/agent/ai-training/session/{attemptId:[0-9a-f]{32}}')
                ->action([Training\SessionController::class, 'page'])
                ->name('agent.ai-training.session'),
            Route::post('/agent/ai-training/session/{attemptId:[0-9a-f]{32}}/connect')
                ->action([Training\SessionController::class, 'connect'])
                ->name('agent.ai-training.session.connect'),
            Route::post('/agent/ai-training/session/{attemptId:[0-9a-f]{32}}/tool')
                ->action([Training\SessionController::class, 'tool'])
                ->name('agent.ai-training.session.tool'),
            Route::post('/agent/ai-training/session/{attemptId:[0-9a-f]{32}}/call-done')
                ->action([Training\SessionController::class, 'callDone'])
                ->name('agent.ai-training.session.call-done'),
            Route::post('/agent/ai-training/session/{attemptId:[0-9a-f]{32}}/practice')
                ->action([Training\SessionController::class, 'practice'])
                ->name('agent.ai-training.session.practice'),
            Route::post('/agent/ai-training/session/{attemptId:[0-9a-f]{32}}/finish')
                ->action([Training\SessionController::class, 'finish'])
                ->name('agent.ai-training.session.finish'),
            Route::post('/agent/ai-training/session/{attemptId:[0-9a-f]{32}}/cancel')
                ->action([Training\SessionController::class, 'cancel'])
                ->name('agent.ai-training.session.cancel'),
            Route::get('/agent/ai-training/session/{attemptId:[0-9a-f]{32}}/status')
                ->action([Training\SessionController::class, 'status'])
                ->name('agent.ai-training.session.status'),
            Route::post('/agent/ai-training/session/{attemptId:[0-9a-f]{32}}/heartbeat')
                ->action([Training\SessionController::class, 'heartbeat'])
                ->name('agent.ai-training.session.heartbeat'),
            // Training call recordings (every Nth attempt of a person; see CallRecordingPolicy): the page sends the
            // recorded call in parts and closes it. Agents and trainees only — staff attempts are never recorded.
            Route::post('/agent/ai-training/session/{attemptId:[0-9a-f]{32}}/recording')
                ->action([Training\SessionController::class, 'recording'])
                ->name('agent.ai-training.session.recording'),
            Route::post('/agent/ai-training/session/{attemptId:[0-9a-f]{32}}/recording/finish')
                ->action([Training\SessionController::class, 'recordingFinish'])
                ->name('agent.ai-training.session.recording.finish'),
        ),

    // Order58 agents: a separate authenticated realm behind RequireAgentMiddleware. Agents can select any
    // active/ready store and chat with it; they never reach an admin route, and account_id plays no part.
    Group::create()
        ->middleware(RequireAgentMiddleware::class)
        ->middleware(DomainExceptionMiddleware::class)
        ->routes(
            Route::get('/agent')
                ->action(AgentHome\Action::class)
                ->name('agent.home'),
            Route::get('/agent/rule-chat')
                ->action(AgentRuleChat\IndexAction::class)
                ->name('agent.rule-chat.index'),
            Route::post('/agent/rule-chat')
                ->action(AgentRuleChat\StartAction::class)
                ->name('agent.rule-chat.start'),
            Route::get('/agent/rule-chat/history')
                ->action(AgentRuleChat\HistoryAction::class)
                ->name('agent.rule-chat.history'),
            Route::get('/agent/rule-chat/rules')
                ->action(AgentSources\RuleChatRulesAction::class)
                ->name('agent.rule-chat.sources.rules'),
            Route::get('/agent/rule-chat/{conversationId:\d+}')
                ->action(AgentRuleChat\ShowAction::class)
                ->name('agent.rule-chat.show'),
            Route::post('/agent/rule-chat/{conversationId:\d+}')
                ->action(AgentRuleChat\AskAction::class)
                ->name('agent.rule-chat.ask'),
            Route::get('/agent/rule-chat/{conversationId:\d+}/messages/{messageId:\d+}/source/{documentId:\d+}')
                ->action(AgentRuleChat\ShowSourceAction::class)
                ->name('agent.rule-chat.message.source'),
            Route::post('/agent/rule-chat/{conversationId:\d+}/messages/{messageId:\d+}/edit')
                ->action(AgentRuleChat\EditMessageAction::class)
                ->name('agent.rule-chat.message.edit'),
            Route::post('/agent/rule-chat/{conversationId:\d+}/messages/{messageId:\d+}/regenerate')
                ->action(AgentRuleChat\RegenerateMessageAction::class)
                ->name('agent.rule-chat.message.regenerate'),
            Route::post('/agent/rule-chat/{conversationId:\d+}/messages/{messageId:\d+}/score')
                ->action(AgentRuleChat\ScoreMessageAction::class)
                ->name('agent.rule-chat.message.score'),
            Route::post('/agent/rule-chat/{conversationId:\d+}/messages/{messageId:\d+}/dismiss-score')
                ->action(AgentRuleChat\DismissScoreAction::class)
                ->name('agent.rule-chat.message.score.dismiss'),
            Route::get('/agent/stores/{slug}/chat')
                ->action(AgentChat\IndexAction::class)
                ->name('agent.chat.index'),
            Route::post('/agent/stores/{slug}/chat')
                ->action(AgentChat\StartAction::class)
                ->name('agent.chat.start'),
            Route::get('/agent/stores/{slug}/chat/history')
                ->action(AgentChat\HistoryAction::class)
                ->name('agent.chat.history'),
            // Same read-only source transparency as the admin store chat, behind the agent store resolver.
            Route::get('/agent/stores/{slug}/chat/knowledge')
                ->action(AgentSources\KnowledgeAction::class)
                ->name('agent.chat.sources.knowledge'),
            Route::get('/agent/stores/{slug}/chat/rules')
                ->action(AgentSources\StoreRulesAction::class)
                ->name('agent.chat.sources.rules'),
            Route::get('/agent/stores/{slug}/chat/{conversationId:\d+}')
                ->action(AgentChat\ShowAction::class)
                ->name('agent.chat.show'),
            Route::post('/agent/stores/{slug}/chat/{conversationId:\d+}')
                ->action(AgentChat\AskAction::class)
                ->name('agent.chat.ask'),
            Route::get('/agent/stores/{slug}/chat/{conversationId:\d+}/messages/{messageId:\d+}/source/{documentId:\d+}')
                ->action(AgentChat\ShowSourceAction::class)
                ->name('agent.chat.message.source'),
            Route::post('/agent/stores/{slug}/chat/{conversationId:\d+}/messages/{messageId:\d+}/edit')
                ->action(AgentChat\EditMessageAction::class)
                ->name('agent.chat.message.edit'),
            Route::post('/agent/stores/{slug}/chat/{conversationId:\d+}/messages/{messageId:\d+}/regenerate')
                ->action(AgentChat\RegenerateMessageAction::class)
                ->name('agent.chat.message.regenerate'),
            Route::post('/agent/stores/{slug}/chat/{conversationId:\d+}/messages/{messageId:\d+}/score')
                ->action(AgentChat\ScoreMessageAction::class)
                ->name('agent.chat.message.score'),
            Route::post('/agent/stores/{slug}/chat/{conversationId:\d+}/messages/{messageId:\d+}/dismiss-score')
                ->action(AgentChat\DismissScoreAction::class)
                ->name('agent.chat.message.score.dismiss'),

            // ---------------------------------------------------------------------------------------
            // Practice Orders for agents: a READ-ONLY view of the same recordings, orders and demo
            // results the administrators practise with, plus one permitted write — Demo URL.
            //
            // A NESTED group, inside the agent gate rather than beside it. RequireAgentMiddleware has
            // already proved the session; RequirePracticeOrdersMiddleware then adds the three things
            // only this surface needs — an actor identity to attribute an attempt to, a per-request
            // re-read of the agent's role, and an object-level scope. The agent gate itself is
            // untouched, so store chat, rule chat and the rule list cannot regress because of this.
            //
            // **Which stores an agent sees is one rule and one rule only:** the store holds at least
            // one recording that still has its audio and names a source order of that same store. Not
            // `agent_enabled`, not chat or vector readiness, not `active`. PracticeStoreScope owns the
            // predicate, the picker's directory is built from the same SQL, and the middleware
            // re-answers it for whatever this request names — a store, or a recording, including the
            // routes that stream bytes. Knowing an id is not permission.
            //
            // Every route here is a GET except the Demo URL post. **Deliberately NOT mounted:** upload,
            // replace, transcribe, download, every review/* correction endpoint, TTS options and
            // generation, sync-demo-orders, and the topic assign/bulk endpoints. A hand-crafted POST to
            // an administrator address hits RequireOrderTestingAccessMiddleware, which refuses agents
            // outright, so the absence here is the second lock rather than the only one.
            // ---------------------------------------------------------------------------------------
            Group::create()
                ->middleware(RequirePracticeOrdersMiddleware::class)
                ->routes(
                    Route::get('/agent/practice-orders')
                        ->action(AgentPracticeOrders\Action::class)
                        ->name('agent.practice-orders'),

                    // GET only. The administrator route accepts POST because that is where an upload
                    // lands; there is no upload here, so there is no POST.
                    Route::get('/agent/practice-orders/store/{sourceId:\d+}')
                        ->action(AgentPracticeOrdersSurface\StoreAction::class)
                        ->name('agent.practice-orders.store'),

                    // The same actions the administrator surface mounts, at a second address — reading
                    // a transcript and listing a call's recordings are the same question whoever asks
                    // it. No second copy of either reader.
                    Route::get('/agent/practice-orders/store/{sourceId:\d+}/arriving')
                        ->action(AudioToText\Job\Store\ArrivingAction::class)
                        ->name('agent.practice-orders.store.arriving'),
                    Route::get(
                        '/agent/practice-orders/store/{sourceId:\d+}/group/{groupKey}/transcripts',
                    )
                        ->action(AudioToText\Job\Store\Group\TranscriptsAction::class)
                        ->name('agent.practice-orders.store.group.transcripts'),
                    Route::get(
                        '/agent/practice-orders/store/{sourceId:\d+}/group/{groupKey}/recordings',
                    )
                        ->action(OrderTesting\RecordingsAction::class)
                        ->name('agent.practice-orders.store.group.recordings'),

                    // The two routes that stream audio: the uploaded recording, and AI audio that was
                    // generated earlier. Both scoped by the middleware on `publicId`, so a job id
                    // learned elsewhere serves nothing.
                    Route::get('/agent/practice-orders/job/{publicId:[0-9a-f]{32}}/original/file')
                        ->action(AudioToText\Job\Original\File\Action::class)
                        ->name('agent.practice-orders.job.original.file'),
                    Route::get('/agent/practice-orders/job/{publicId:[0-9a-f]{32}}/ai-audio/file')
                        ->action(AudioToText\Job\AiAudio\File\Action::class)
                        ->name('agent.practice-orders.job.ai-audio.file'),

                    // A Case Order call recording, streamed on demand: the agent listens while
                    // recreating the order. The middleware admits it only when the recording belongs
                    // to that order of a store this agent may practise on.
                    Route::get(
                        '/agent/practice-orders/store/{sourceId:\d+}/order/{sourceOrderId:\d+}'
                            . '/recording/{recordingId:\d+}',
                    )
                        ->action(Order58RecordingAudio\Action::class)
                        ->name('agent.practice-orders.order-recording'),

                    // Read-only data the conversation dialog draws itself from, and the progress poll
                    // a recording still being transcribed uses.
                    Route::get('/agent/practice-orders/job/{publicId:[0-9a-f]{32}}/review/fragment')
                        ->action(AudioToText\Job\Review\Fragment\AgentReadOnlyAction::class)
                        ->name('agent.practice-orders.job.review.fragment'),
                    Route::get('/agent/practice-orders/job/{publicId:[0-9a-f]{32}}/status')
                        ->action(AudioToText\Job\Status\Action::class)
                        ->name('agent.practice-orders.job.status'),

                    // **The one write.** The same action, the same service, the same gap lock and the
                    // same one-open-attempt rule; only the actor differs, and the actor comes from the
                    // middleware rather than from the body.
                    // What the agent's browser reports about reading a conversation aloud. POST
                    // only, scoped by `{publicId}` so the middleware above admits the recording
                    // before the action runs, and writing nothing but its own two tables.
                    Route::post('/agent/practice-orders/job/{publicId:[0-9a-f]{32}}/playback')
                        ->action(AgentPracticeOrders\PlaybackEventAction::class)
                        ->name('agent.practice-orders.job.playback'),
                    Route::post('/agent/practice-orders/store/{sourceId:\d+}/demo-url')
                        // The agent surface's own subclass of that endpoint, not the endpoint
                        // itself. Same attempt, same actor, same URL allow-list — what it changes
                        // is where a refusal and the no-script continue page send the browser:
                        // back here, rather than to Manage Orders, which this realm's gate refuses.
                        ->action(AgentPracticeOrders\DemoUrlAction::class)
                        ->name('agent.practice-orders.demo-url'),

                    // What the trainee produced, and how it compares with the original. Read-only.
                    // Same split as the administrator surface: "View (N)" opens the history, and
                    // the flat list it used to open is one click away from that page's toolbar.
                    Route::get(
                        '/agent/practice-orders/store/{sourceId:\d+}/order/{sourceOrderId:\d+}/demo-orders',
                    )
                        ->action(AgentPracticeOrders\PracticeAttemptsAction::class)
                        ->name('agent.practice-orders.demo-orders'),
                    // The same endpoint, at the agent's own address. Its subclass refuses any
                    // practitioner but the signed-in agent, so the realm and id in the path cannot
                    // be edited into somebody else's results.
                    Route::get(
                        '/agent/practice-orders/store/{sourceId:\d+}/order/{sourceOrderId:\d+}'
                            . '/demo-orders/tries/{realm:[A-Z]+}/{actorId:\d+}',
                    )
                        ->action(AgentPracticeOrders\PractitionerTriesAction::class)
                        ->name('agent.practice-orders.demo-orders.tries'),
                    Route::get(
                        '/agent/practice-orders/store/{sourceId:\d+}/order/{sourceOrderId:\d+}'
                            . '/demo-orders/all',
                    )
                        ->action(AgentPracticeOrders\DemoOrdersAction::class)
                        ->name('agent.practice-orders.demo-orders.all'),
                    Route::get(
                        '/agent/practice-orders/store/{sourceId:\d+}/order/{sourceOrderId:\d+}'
                            . '/demo/{demoOrderId:\d+}',
                    )
                        ->action(AgentPracticeOrders\CompareAction::class)
                        ->name('agent.practice-orders.demo-compare'),
                    Route::get(
                        '/agent/practice-orders/store/{sourceId:\d+}/order/{sourceOrderId:\d+}'
                            . '/demo/{demoOrderId:\d+}/receipt',
                    )
                        ->action(AgentPracticeOrders\ReceiptAction::class)
                        ->name('agent.practice-orders.demo-receipt'),
                ),
        ),
];
