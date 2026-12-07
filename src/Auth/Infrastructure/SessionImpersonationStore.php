<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure;

use App\Auth\Application\ImpersonationContext;
use App\Auth\Application\ImpersonationStoreInterface;
use Yiisoft\Session\SessionInterface;

use function is_array;

/**
 * The impersonation context in the PSR session, under its own key beside `kf.admin_id` and `kf.agent`.
 *
 * Nothing here is ever written to a cookie or a page: the browser holds only the session id.
 */
final readonly class SessionImpersonationStore implements ImpersonationStoreInterface
{
    /** Also named by the two identity stores, which drop it whenever an identity is stored or cleared. */
    public const SESSION_KEY = 'kf.impersonation';

    public function __construct(private SessionInterface $session) {}

    public function begin(ImpersonationContext $context): void
    {
        $this->session->set(self::SESSION_KEY, $context->toArray());
    }

    public function current(): ?ImpersonationContext
    {
        $value = $this->session->get(self::SESSION_KEY);

        return is_array($value) ? ImpersonationContext::fromArray($value) : null;
    }

    public function end(): void
    {
        if ($this->session->has(self::SESSION_KEY)) {
            $this->session->remove(self::SESSION_KEY);
        }
    }
}
