<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Integration\Pause\Fixtures;

use Nowo\UserKitBundle\Pause\RecentAuthenticationCheckerInterface;

/**
 * Host recent-authentication check of the tests.
 */
final class RecentAuth implements RecentAuthenticationCheckerInterface
{
    public bool $recent = false;

    public function isRecentlyAuthenticated(object $user): bool
    {
        return $this->recent;
    }
}
