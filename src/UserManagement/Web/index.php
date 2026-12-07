<?php

declare(strict_types=1);

use App\Shared\Application\Time\AppTimeZone;
use App\UserManagement\Domain\ManagedUser;
use App\UserManagement\Domain\UserListQuery;
use App\UserManagement\Web\UserManagementAsset;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * User Management: Order58 agents, operation users and trainees, with their Knowledge Forge sign-in history
 * and "Login as User". Every value printed is encoded. No password, token or contact detail is ever shown.
 *
 * @var Yiisoft\View\WebView $this
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var UrlGeneratorInterface $urlGenerator
 * @var Yiisoft\Yii\View\Renderer\Csrf $csrf
 * @var UserListQuery $query
 * @var list<ManagedUser> $users
 * @var int $total
 * @var int $pageCount
 * @var DateTimeImmutable|null $syncedAt
 * @var bool $failed
 * @var AppTimeZone $timeZone
 * @var array{ok: bool, message: string}|null $syncResult how the last Sync Users press ended (after its reload)
 */

$assetManager->register(UserManagementAsset::class);

$this->setTitle('User Management');
$this->setParameter('breadcrumbs', [['label' => 'User Management']]);

$indexUrl = $urlGenerator->generate('admin.users');
$pageUrl = static function (int $page) use ($indexUrl, $query): string {
    $params = $query->toParams() + ($page > 1 ? ['page' => (string) $page] : []);

    return $indexUrl . ($params === [] ? '' : '?' . http_build_query($params));
};
$returnQuery = http_build_query($query->toParams(true));
$syncUrl = $urlGenerator->generate('admin.users.sync');
$first = $total === 0 ? 0 : $query->offset() + 1;
$last = min($total, $query->offset() + $query->perPage);
$when = static fn(?DateTimeImmutable $at): string => $at === null ? '—' : $timeZone->format($at, 'M j, Y g:i A T');
// Type colours are kept apart from the status colours (green / amber / red), so the two never read alike.
$typeBadge = static fn(string $type): string => match ($type) {
    'agent' => 'badge--info',
    'operation' => 'badge--muted',
    'trainee' => 'um-type--trainee',
    default => 'badge--muted',
};
?>
<div class="um" data-um>
<div class="page-header">
    <div>
        <h1 class="page-header__title">User Management</h1>
        <p class="page-header__subtitle">
            Order58 agents, operation users and trainees, with their Knowledge Forge sign-in history.
            “Login as User” lets you see the application exactly as that user does.
        </p>
    </div>
    <div class="page-header__actions">
        <form method="post" action="<?= Html::encodeAttribute($syncUrl) ?>" data-um-sync-form>
            <?= $csrf->hiddenInput() ?>
            <input type="hidden" name="return" value="<?= Html::encodeAttribute($returnQuery) ?>">
            <button class="btn btn--primary um-sync-btn" type="submit" data-um-sync-button>
                <span class="um-sync-btn__icon" aria-hidden="true">⟳</span>
                <span class="um-spinner" aria-hidden="true" hidden></span>
                <span data-um-sync-label>Sync Users</span>
            </button>
        </form>
    </div>
</div>

<div class="alert alert--info um-sync-status" role="status" aria-live="polite" data-um-sync hidden>
    <span class="um-spinner um-spinner--inline" aria-hidden="true"></span>
    <span><strong>Syncing users from Order58…</strong> The list refreshes as soon as it finishes.</span>
</div>
<p class="alert alert--error" role="alert" data-um-sync-error hidden></p>
<?php if ($syncResult !== null): ?>
    <p class="alert <?= $syncResult['ok'] ? 'alert--success' : 'alert--error' ?>" role="status" data-um-sync-result="<?= $syncResult['ok'] ? 'ok' : 'failed' ?>">
        <?= Html::encode($syncResult['message']) ?>
    </p>
<?php endif; ?>

<form class="card um-filters" method="get" action="<?= Html::encodeAttribute($indexUrl) ?>">
    <div class="field um-filters__search">
        <label class="field__label" for="um-filter-q">Search</label>
        <input class="field__control" id="um-filter-q" name="q" maxlength="100" placeholder="Username, name or Order58 User ID"
               value="<?= Html::encodeAttribute($query->search) ?>">
    </div>
    <div class="field">
        <label class="field__label" for="um-filter-type">User type</label>
        <select class="field__control" id="um-filter-type" name="type">
            <option value="">All types</option>
            <?php foreach (UserListQuery::TYPES as $value => $label): ?>
                <option value="<?= $value ?>"<?= $query->type === $value ? ' selected' : '' ?>><?= Html::encode($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label class="field__label" for="um-filter-status">Account status</label>
        <select class="field__control" id="um-filter-status" name="status">
            <option value="">All statuses</option>
            <?php foreach (['active' => 'Active', 'inactive' => 'Inactive', 'disabled' => 'Disabled'] as $value => $label): ?>
                <option value="<?= $value ?>"<?= $query->status === $value ? ' selected' : '' ?>><?= Html::encode($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label class="field__label" for="um-filter-size">Per page</label>
        <select class="field__control" id="um-filter-size" name="per_page">
            <?php foreach (UserListQuery::PAGE_SIZES as $size): ?>
                <option value="<?= $size ?>"<?= $query->perPage === $size ? ' selected' : '' ?>><?= $size ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="um-filters__actions">
        <button class="btn btn--primary" type="submit">Apply filters</button>
        <a class="btn btn--secondary" href="<?= Html::encodeAttribute($indexUrl) ?>">Reset filters</a>
    </div>
</form>

<div class="card um-list">
    <?php if ($failed): ?>
        <p class="alert alert--error" role="alert">The user directory could not be read just now. Try again in a moment.</p>
    <?php else: ?>
        <p class="um-list__summary" role="status">
            <?php if ($total === 0): ?>
                No users match these filters.
            <?php else: ?>
                Showing <?= $first ?>–<?= $last ?> of <?= number_format($total) ?> user<?= $total === 1 ? '' : 's' ?>.
            <?php endif; ?>
            <span class="um-list__source">
                From the Order58 user directory<?= $syncedAt === null ? '' : ', last synced ' . Html::encode($timeZone->format($syncedAt, 'M j, Y g:i A T')) ?>.
                Eligibility is re-checked with Order58 when you log in as a user.
            </span>
        </p>
        <div class="table-wrap um-table-wrap">
            <table class="table um-table">
                <colgroup>
                    <col class="um-col-username"><col class="um-col-name"><col class="um-col-type"><col class="um-col-status">
                    <col class="um-col-date"><col class="um-col-date"><col class="um-col-action">
                </colgroup>
                <thead>
                    <tr>
                        <th scope="col">Username</th>
                        <th scope="col">Full Name</th>
                        <th scope="col">User Type</th>
                        <th scope="col">Account Status</th>
                        <th scope="col">First Login</th>
                        <th scope="col">Last Login</th>
                        <th scope="col" class="um-action-cell">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($users === []): ?>
                        <tr><td colspan="7" class="um-empty">No users match these filters. Try another type, status or search.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($users as $user): ?>
                        <?php $role = $user->role(); ?>
                        <tr data-um-user="<?= $user->adminId ?>">
                            <td class="um-strong um-wrap"><?= Html::encode($user->username) ?></td>
                            <td><?= Html::encode($user->displayName) ?></td>
                            <td><span class="badge <?= $typeBadge($user->userType) ?>"><?= Html::encode($role?->label() ?? $user->userType) ?></span></td>
                            <td><span class="badge <?= $user->statusBadge() ?>"><?= Html::encode($user->statusLabel()) ?></span></td>
                            <td<?= $user->firstLoginAt === null ? ' class="util-muted"' : '' ?>><?= Html::encode($when($user->firstLoginAt)) ?></td>
                            <td<?= $user->lastLoginAt === null ? ' class="util-muted"' : '' ?>><?= Html::encode($when($user->lastLoginAt)) ?></td>
                            <td class="um-action-cell">
                                <?php if ($user->offersImpersonation() && $role !== null): ?>
                                    <button class="btn btn--primary btn--sm um-action-btn" type="button" data-um-impersonate
                                            data-um-action="<?= Html::encodeAttribute($urlGenerator->generate('admin.users.impersonate', ['adminId' => $user->adminId])) ?>"
                                            data-um-username="<?= Html::encodeAttribute($user->username) ?>"
                                            data-um-role="<?= Html::encodeAttribute($role->label()) ?>"
                                            data-um-status="<?= Html::encodeAttribute($user->statusLabel()) ?>">Login as User</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= $this->render(dirname(__DIR__, 2) . '/Web/Shared/_partial/pager', [
            'page' => $query->page,
            'pageCount' => $pageCount,
            'pageUrl' => $pageUrl,
        ]) ?>
    <?php endif; ?>
</div>
</div>

<dialog class="source-modal um-dialog" id="um-confirm" data-um-dialog aria-labelledby="um-confirm-title">
    <div class="source-modal__head">
        <h2 class="source-modal__title" id="um-confirm-title">Login as User</h2>
        <button class="source-modal__close um-dialog__close" type="button" data-um-close aria-label="Close">&times;</button>
    </div>
    <div class="source-modal__body um-dialog__body">
        <p>
            You are about to log in as <strong data-um-confirm-username></strong>
            (<span data-um-confirm-role></span>).
        </p>
        <p>
            Account status: <strong data-um-confirm-status></strong>
            <span class="util-muted">— as the user directory last synced it. Order58 is asked for the current
            account when you continue; an inactive or disabled account can still be logged in as here, and its
            status in Order58 is not changed.</span>
        </p>
        <p class="util-muted">
            You will see Knowledge Forge exactly as this user does, with only their permissions, until you press
            “Return to Admin” (or for at most the configured time limit). Your administrator pages are closed in
            every tab meanwhile. The user's own sign-in history is not changed, and the switch is recorded in the
            audit log.
        </p>
        <form method="post" action="" data-um-form>
            <?= $csrf->hiddenInput() ?>
            <input type="hidden" name="return" value="<?= Html::encodeAttribute($returnQuery) ?>">
            <div class="um-dialog__actions">
                <button class="btn btn--secondary" type="button" data-um-close>Cancel</button>
                <button class="btn btn--primary" type="submit" data-um-confirm>Login as User</button>
            </div>
        </form>
    </div>
</dialog>
