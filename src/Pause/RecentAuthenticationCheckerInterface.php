<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

/**
 * 1.25.0 port (Q-UP-7): whether the user confirmed their identity recently enough to pause the account. Used by the
 * pause page only with `account_pause_ui.require_recent_auth: true` (off by default: a pause is reversible at once).
 */
interface RecentAuthenticationCheckerInterface
{
    /**
     * Whether `$user` authenticated recently enough for a sensitive action.
     */
    public function isRecentlyAuthenticated(object $user): bool;
}
