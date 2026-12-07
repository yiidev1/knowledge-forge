<?php

declare(strict_types=1);

use App\Agent\Domain\Order58Role;
use App\Auth\Application\CurrentImpersonation;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;
use Yiisoft\Yii\View\Renderer\Csrf;

/**
 * The impersonation banner, drawn by the administrator and agent layouts on every page while an
 * administrator is logged in as an Order58 user. Rendered only when the context has been checked against
 * the session this request ({@see CurrentImpersonation}). Return to Admin is a POST with the CSRF token.
 *
 * @var CurrentImpersonation $impersonation
 * @var UrlGeneratorInterface $urlGenerator
 * @var Csrf $csrf
 */

$context = $impersonation->context();

if ($context === null) {
    return;
}

$roleLabel = Order58Role::fromUserType($context->targetUserType)?->label() ?? $context->targetUserType;
// The status Order58 reported when the impersonation began (an inactive or disabled account may be acted as).
$statusLabel = match ($context->targetStatus) {
    'active' => 'Active',
    'inactive' => 'Inactive',
    'disable' => 'Disabled',
    '' => '',
    default => $context->targetStatus,
};
$endsAt = $impersonation->endsAtLabel();
?>
<div class="um-banner" role="status" data-um-banner>
    <p class="um-banner__text">
        <strong>Impersonation Mode</strong> — You are currently logged in as
        <strong data-um-banner-user><?= Html::encode($context->targetUsername) ?></strong>
        (<span data-um-banner-role><?= Html::encode($roleLabel) ?></span>).
        <span class="um-banner__meta">
            <?php if ($statusLabel !== ''): ?>Account status: <strong data-um-banner-status><?= Html::encode($statusLabel) ?></strong> · <?php endif; ?>Administrator: <?= Html::encode($context->adminUsername) ?><?= $endsAt === '' ? '' : ' · ends automatically at ' . Html::encode($endsAt) ?>
        </span>
    </p>
    <form method="post" action="<?= Html::encodeAttribute($urlGenerator->generate('impersonation.stop')) ?>">
        <?= $csrf->hiddenInput() ?>
        <button class="btn btn--primary btn--sm um-banner__return" type="submit" data-um-return>Return to Admin</button>
    </form>
</div>
