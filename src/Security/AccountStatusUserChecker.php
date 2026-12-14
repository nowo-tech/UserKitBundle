<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Security;

use Nowo\UserKitBundle\Model\AccountStatusInterface;
use Nowo\UserKitBundle\Pause\AccountPauseManagerInterface;
use Nowo\UserKitBundle\Pause\Security\AccountPausedAuthException;
use Nowo\UserKitBundle\Profile\ProfileRegistry;
use Nowo\UserKitBundle\Profile\ProfileSettings;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Blocks disabled accounts during authentication.
 *
 * Checks run in both {@see checkPreAuth()} and {@see checkPostAuth()} so AuthKit
 * flows that call Symfony Security::login() (magic login, social, QR) are covered —
 * those paths invoke pre-auth only.
 *
 * 1.25.0: a paused account signs in like any other (the request gate limits what it reaches), unless its profile sets
 * `account_pause.block_sign_in: true`, then {@see AccountPausedAuthException} refuses the sign-in.
 */
final readonly class AccountStatusUserChecker implements UserCheckerInterface
{
    /**
     * Receives the profile registry and the property accessor.
     */
    public function __construct(
        private ProfileRegistry $registry,
        private PropertyAccessorInterface $propertyAccessor,
        private ?AccountPauseManagerInterface $pauses = null,
    ) {
    }

    /**
     * Rejects disabled accounts before authentication.
     */
    public function checkPreAuth(UserInterface $user): void
    {
        $this->assertAccountEnabled($user);
    }

    /**
     * Rejects disabled accounts after authentication.
     */
    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        $this->assertAccountEnabled($user);
    }

    private function assertAccountEnabled(UserInterface $user): void
    {
        $profile = $this->registry->resolveForObject($user);
        if (!$profile instanceof ProfileSettings || !$profile->accountStatusEnabled) {
            return;
        }

        if ($this->isAccountEnabled($user, $profile->enabledField)) {
            if ($profile->accountPause?->blockSignIn === true && $this->pauses?->status($user)->isPaused() === true) {
                $exception = new AccountPausedAuthException();
                $exception->setUser($user);

                throw $exception;
            }

            return;
        }

        $exception = new DisabledException('User account is disabled.');
        $exception->setUser($user);

        throw $exception;
    }

    private function isAccountEnabled(UserInterface $user, string $enabledField): bool
    {
        if ($user instanceof AccountStatusInterface) {
            return $user->isEnabled();
        }

        if (!$this->propertyAccessor->isReadable($user, $enabledField)) {
            return true;
        }

        $value = $this->propertyAccessor->getValue($user, $enabledField);

        return (bool) $value;
    }
}
