<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

use Nowo\UserKitBundle\Model\PausableAccountInterface;
use Nowo\UserKitBundle\Pause\Exception\AccountPausedException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * 1.25.0: guards a mutation of the application against a paused account (the request gate already blocks the routes a
 * pause does not allow; call this in services reached another way, e.g. Messenger handlers or API platforms).
 */
final readonly class AccountPauseGuard
{
    public function __construct(
        private AccountPauseManagerInterface $pauses,
        private ?TokenStorageInterface $tokens = null,
        private ?AccountPauseStoreInterface $store = null,
    ) {
    }

    /**
     * Meant for the acting account (the signed-in user, or the actor of a message). The exception carries the end of
     * the pause only when `$user` is the signed-in user (same class and identifier): another account's end date is
     * never put in an answer (audit QUA-12).
     *
     * @throws AccountPausedException (`PAUSE_001`) when the account is paused
     */
    public function assertActive(object $user): void
    {
        $status = $this->pauses->status($user);
        if ($status->isPaused()) {
            throw new AccountPausedException($this->isSignedIn($user) ? $status->pausedUntil : null);
        }
    }

    private function isSignedIn(object $user): bool
    {
        $current = $this->tokens?->getToken()?->getUser();
        if ($current === $user) {
            return true;
        }
        if (!$current instanceof PausableAccountInterface || $current::class !== $user::class || !$this->store instanceof AccountPauseStoreInterface) {
            return false;
        }
        $id = $this->store->idOf($user);

        return $id !== null && $id === $this->store->idOf($current);
    }

    /**
     * Whether the account is paused now.
     */
    public function isPaused(object $user): bool
    {
        return $this->pauses->status($user)->isPaused();
    }
}
