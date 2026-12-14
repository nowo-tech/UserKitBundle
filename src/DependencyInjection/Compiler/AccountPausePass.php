<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\DependencyInjection\Compiler;

use LogicException;
use Nowo\UserKitBundle\DependencyInjection\AccountPauseLoader;
use Nowo\UserKitBundle\Pause\RecentAuthenticationCheckerInterface;
use Nowo\UserKitBundle\Session\DefaultSessionInvalidator;
use Nowo\UserKitBundle\Session\SessionInvalidatorInterface;
use Nowo\UserKitBundle\Sessions\Epoch\RememberMeEpoch;
use Nowo\UserKitBundle\Sessions\UserSessionManager;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function implode;
use function sort;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * 1.25.0: refuses an account pause that could not keep its promises.
 *
 * - Q-UP-4: a pause revokes every session of the account; without the session registry (`sessions.enabled`) the
 *   profile's {@see SessionInvalidatorInterface} does it, so the no-op {@see DefaultSessionInvalidator} is refused.
 * - Audit QUA-3: a remember-me cookie would sign a paused account back in on another device. With a `remember_me`
 *   firewall the pause needs the remember-me epoch (`sessions.remember_me_epoch.enabled`), which `revokeAll()` bumps
 *   so every cookie issued before the pause is refused.
 * - Q-UP-7: `account_pause_ui.require_recent_auth` needs a {@see RecentAuthenticationCheckerInterface} service.
 */
final class AccountPausePass implements CompilerPassInterface
{
    /** Service id prefix of SecurityBundle's remember-me authenticators (+ firewall name). */
    public const REMEMBER_ME_AUTHENTICATOR_PREFIX = 'security.authenticator.remember_me.';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter(AccountPauseLoader::ENABLED_PARAMETER) || $container->getParameter(AccountPauseLoader::ENABLED_PARAMETER) !== true) {
            return;
        }
        if (!$container->hasDefinition(UserSessionManager::class) && $this->invalidatorIsNoOp($container)) {
            throw new LogicException('NowoUserKitBundle: profiles.<name>.account_pause.enabled revokes every session of a paused account. Enable the session registry (nowo_user_kit.sessions.enabled: true) or alias ' . SessionInvalidatorInterface::class . ' to a service that invalidates the sessions of a user.');
        }
        $firewalls = $this->rememberMeFirewalls($container);
        if ($firewalls !== [] && !$container->hasDefinition(RememberMeEpoch::class)) {
            throw new LogicException(sprintf('NowoUserKitBundle: profiles.<name>.account_pause.enabled signs a paused account out everywhere, but the firewall(s) "%s" use remember_me and its cookies would sign the account back in. Enable the session registry with the remember-me epoch (nowo_user_kit.sessions.enabled: true and sessions.remember_me_epoch.enabled: true), or remove remember_me from those firewalls.', implode('", "', $firewalls)));
        }
        if ($container->hasParameter(AccountPauseLoader::RECENT_AUTH_PARAMETER) && $container->getParameter(AccountPauseLoader::RECENT_AUTH_PARAMETER) === true && !$container->has(RecentAuthenticationCheckerInterface::class)) {
            throw new LogicException('NowoUserKitBundle: account_pause_ui.require_recent_auth needs a service for ' . RecentAuthenticationCheckerInterface::class . ' (alias the interface to your recent-authentication check).');
        }
    }

    /**
     * Names of the firewalls with a remember-me authenticator (`security.authenticator.remember_me.<firewall>`).
     *
     * @return list<string>
     */
    private function rememberMeFirewalls(ContainerBuilder $container): array
    {
        $names = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            if (str_starts_with($id, self::REMEMBER_ME_AUTHENTICATOR_PREFIX)) {
                $names[] = substr($id, strlen(self::REMEMBER_ME_AUTHENTICATOR_PREFIX));
            }
        }
        sort($names);

        return $names;
    }

    private function invalidatorIsNoOp(ContainerBuilder $container): bool
    {
        if (!$container->has(SessionInvalidatorInterface::class)) {
            return true;
        }

        return $container->findDefinition(SessionInvalidatorInterface::class)->getClass() === DefaultSessionInvalidator::class;
    }
}
