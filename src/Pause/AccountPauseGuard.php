<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

use Nowo\UserKitBundle\Pause\Exception\AccountPausedException;

/**
 * 1.25.0: guards a mutation of the application against a paused account (the request gate already blocks the routes a
 * pause does not allow; call this in services reached another way, e.g. Messenger handlers or API platforms).
 */
final readonly class AccountPauseGuard
{
    public function __construct(
        private AccountPauseManagerInterface $pauses,
    ) {
    }

    /**
     * @throws AccountPausedException (`PAUSE_001`) when the account is paused
     */
    public function assertActive(object $user): void
    {
        $status = $this->pauses->status($user);
        if ($status->isPaused()) {
            throw new AccountPausedException($status->pausedUntil);
        }
    }

    /**
     * Whether the account is paused now.
     */
    public function isPaused(object $user): bool
    {
        return $this->pauses->status($user)->isPaused();
    }
}
