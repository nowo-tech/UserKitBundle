<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Integration\Pause\Fixtures;

use Nowo\UserKitBundle\Attribute\AllowedWhilePaused;
use Nowo\UserKitBundle\Pause\AccountPauseGuard;
use Nowo\UserKitBundle\Pause\Exception\AccountAlreadyPausedException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Host pages of the account pause tests.
 */
final readonly class PauseTestController
{
    public function __construct(
        private TokenStorageInterface $tokens,
        private AccountPauseGuard $guard,
    ) {
    }

    #[AllowedWhilePaused]
    public function export(): Response
    {
        return new Response('export');
    }

    public function plain(): Response
    {
        return new Response('plain');
    }

    /**
     * An allowed route whose service guards a mutation (AccountPausedException → 403 / redirect).
     */
    #[AllowedWhilePaused]
    public function guarded(): Response
    {
        $user = $this->tokens->getToken()?->getUser();
        if ($user instanceof UserInterface) {
            $this->guard->assertActive($user);
        }

        return new Response('mutated');
    }

    #[AllowedWhilePaused]
    public function alreadyPaused(): Response
    {
        throw new AccountAlreadyPausedException();
    }
}
