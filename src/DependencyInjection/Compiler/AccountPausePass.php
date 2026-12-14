<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\DependencyInjection\Compiler;

use LogicException;
use Nowo\UserKitBundle\DependencyInjection\AccountPauseLoader;
use Nowo\UserKitBundle\Pause\RecentAuthenticationCheckerInterface;
use Nowo\UserKitBundle\Session\DefaultSessionInvalidator;
use Nowo\UserKitBundle\Session\SessionInvalidatorInterface;
use Nowo\UserKitBundle\Sessions\UserSessionManager;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * 1.25.0: refuses an account pause that could not keep its promises.
 *
 * - Q-UP-4: a pause revokes every session of the account; without the session registry (`sessions.enabled`) the
 *   profile's {@see SessionInvalidatorInterface} does it, so the no-op {@see DefaultSessionInvalidator} is refused.
 * - Q-UP-7: `account_pause_ui.require_recent_auth` needs a {@see RecentAuthenticationCheckerInterface} service.
 */
final class AccountPausePass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(AccountPauseLoader::ENABLED_PARAMETER) || $container->getParameter(AccountPauseLoader::ENABLED_PARAMETER) !== true) {
            return;
        }
        if (!$container->hasDefinition(UserSessionManager::class) && $this->invalidatorIsNoOp($container)) {
            throw new LogicException('NowoUserKitBundle: profiles.<name>.account_pause.enabled revokes every session of a paused account. Enable the session registry (nowo_user_kit.sessions.enabled: true) or alias ' . SessionInvalidatorInterface::class . ' to a service that invalidates the sessions of a user.');
        }
        if ($container->hasParameter(AccountPauseLoader::RECENT_AUTH_PARAMETER) && $container->getParameter(AccountPauseLoader::RECENT_AUTH_PARAMETER) === true && !$container->has(RecentAuthenticationCheckerInterface::class)) {
            throw new LogicException('NowoUserKitBundle: account_pause_ui.require_recent_auth needs a service for ' . RecentAuthenticationCheckerInterface::class . ' (alias the interface to your recent-authentication check).');
        }
    }

    private function invalidatorIsNoOp(ContainerBuilder $container): bool
    {
        if (!$container->has(SessionInvalidatorInterface::class)) {
            return true;
        }

        return $container->findDefinition(SessionInvalidatorInterface::class)->getClass() === DefaultSessionInvalidator::class;
    }
}
