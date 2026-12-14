<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

/**
 * 1.25.0 port: decides whether a request of a paused account may go on. Alias this interface to a service of yours to
 * decide by path, method or firewall; the request gate asks it first.
 */
interface PausedRequestPolicyInterface
{
    /**
     * True: allowed; false: blocked; null: defer to `#[AllowedWhilePaused]` and `account_pause.allowed_routes`.
     */
    public function isAllowedWhilePaused(PausedRequest $request): ?bool;
}
