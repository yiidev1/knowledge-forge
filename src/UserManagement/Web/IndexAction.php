<?php

declare(strict_types=1);

namespace App\UserManagement\Web;

use App\Order58\Domain\Order58SyncType;
use App\Order58\Domain\SyncRun;
use App\Order58\Domain\SyncRunRepositoryInterface;
use App\Order58\Domain\SyncRunStatus;
use App\Shared\Application\Time\AppTimeZone;
use App\UserManagement\Domain\UserListQuery;
use App\UserManagement\Infrastructure\DbManagedUserReader;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use Psr\Log\LoggerInterface;
use Yiisoft\Yii\View\Renderer\WebViewRenderer;

use function ceil;
use function ctype_digit;
use function is_string;
use function max;
use function sprintf;
use function strlen;

/**
 * User Management (GET /admin/users), administrators only.
 *
 * Two queries for the page (rows and count) and one for the directory's freshness — no Order58 request is
 * made to draw it. If the local directory cannot be read the page still renders, with an error in place of
 * the table, rather than failing outright.
 *
 * Sync Users ({@see SyncUsersAction}) reloads the list with `?synced=<run id>`, which shows how it ended.
 */
final readonly class IndexAction
{
    public function __construct(
        private WebViewRenderer $viewRenderer,
        private DbManagedUserReader $users,
        private AppTimeZone $timeZone,
        private LoggerInterface $logger,
        private SyncRunRepositoryInterface $runs,
    ) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $query = UserListQuery::fromRequest($request->getQueryParams());
        $users = [];
        $total = 0;
        $pageCount = 1;
        $syncedAt = null;
        $failed = false;

        try {
            $total = $this->users->count($query);
            $pageCount = max(1, (int) ceil($total / $query->perPage));

            if ($query->page > $pageCount) {
                $query = $query->withPage($pageCount);
            }

            $users = $this->users->page($query);
            $syncedAt = $this->users->lastSyncedAt();
        } catch (Throwable $e) {
            $failed = true;
            $this->logger->error('User Management could not read the user directory.', [
                'reason' => 'user_management_read_failed',
                'error_message' => $e->getMessage(),
            ]);
        }

        $params = $request->getQueryParams();
        $syncResult = null;

        try {
            $finished = $this->agentsRun($params['synced'] ?? null);
            $syncResult = $finished !== null && $finished->status()->isTerminal() ? $this->result($finished) : null;
            $syncedAt = $this->runs->lastSuccessfulAtByType()[Order58SyncType::Agents->value] ?? $syncedAt;
        } catch (Throwable $e) {
            $this->logger->error('User Management could not read the user sync state.', [
                'reason' => 'user_management_sync_state_failed',
                'error_message' => $e->getMessage(),
            ]);
        }

        return $this->viewRenderer
            ->withLayout('@src/Web/Shared/Layout/Admin/layout.php')
            ->render(__DIR__ . '/index', [
                'syncResult' => $syncResult,
                'query' => $query,
                'users' => $users,
                'total' => $total,
                'pageCount' => $pageCount,
                'syncedAt' => $syncedAt,
                'failed' => $failed,
                'timeZone' => $this->timeZone,
            ]);
    }

    private function agentsRun(mixed $id): ?SyncRun
    {
        if (!is_string($id) || !ctype_digit($id) || $id === '0' || strlen($id) > 18) {
            return null;
        }

        $run = $this->runs->findById((int) $id);

        return $run !== null && $run->type() === Order58SyncType::Agents ? $run : null;
    }

    /** @return array{ok: bool, message: string} */
    private function result(SyncRun $run): array
    {
        $p = $run->progress();

        if ($run->status() === SyncRunStatus::Failed) {
            return ['ok' => false, 'message' => sprintf(
                'The user sync failed%s. Users saved before the failure are kept; nothing else changed. Details are on Order58 Data Management.',
                $run->errorCode() === null ? '' : ' (' . $run->errorCode() . ')',
            )];
        }

        return ['ok' => true, 'message' => sprintf(
            'Users synced from Order58%s: %d new, %d updated, %d unchanged, %d marked inactive (no longer returned by Order58).',
            $run->status() === SyncRunStatus::CompletedWithWarnings ? ' with warnings' : '',
            $p->created,
            $p->updated,
            $p->unchanged,
            $p->deactivated,
        )];
    }
}
