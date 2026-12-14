<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\DependencyInjection;

use Nowo\FormKitBundle\Form\CsrfOnlyFormFactory;
use Nowo\UserKitBundle\OwnerImage\OwnerImages;
use Nowo\UserKitBundle\Pause\AccountPauseGuard;
use Nowo\UserKitBundle\Pause\AccountPauseManager;
use Nowo\UserKitBundle\Pause\AccountPauseManagerInterface;
use Nowo\UserKitBundle\Pause\AccountPauseStoreInterface;
use Nowo\UserKitBundle\Pause\Command\SweepPausesCommand;
use Nowo\UserKitBundle\Pause\Controller\AccountPauseController;
use Nowo\UserKitBundle\Pause\Doctrine\DoctrineAccountPauseStore;
use Nowo\UserKitBundle\Pause\Http\PausedAccountListener;
use Nowo\UserKitBundle\Pause\PausedRequestPolicyInterface;
use Nowo\UserKitBundle\Pause\PersonalData\AccountPauseEraser;
use Nowo\UserKitBundle\Pause\PersonalData\AccountPauseExportProvider;
use Nowo\UserKitBundle\Pause\RecentAuthenticationCheckerInterface;
use Nowo\UserKitBundle\Pause\Routing\AccountPauseRouteLoader;
use Nowo\UserKitBundle\Pause\Security\AccountPauseVoter;
use Nowo\UserKitBundle\Pause\Ui\AccountPausePages;
use Nowo\UserKitBundle\Profile\ProfileRegistry;
use Nowo\UserKitBundle\Session\SessionInvalidatorInterface;
use Nowo\UserKitBundle\Sessions\Transaction\CommitQueue;
use Nowo\UserKitBundle\Sessions\UserSessionsInterface;
use Nowo\UserKitBundle\Transaction\UserKitTransactionRunner;
use Psr\Clock\ClockInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelEvents;

use function array_filter;
use function array_key_exists;
use function is_array;
use function is_bool;
use function is_string;
use function sprintf;

/**
 * 1.25.0: registers the account pause services when a profile enables `account_pause` (nothing otherwise, except the
 * route loader, which then mounts nothing) and prepends the FormKit profile of the pages.
 */
final class AccountPauseLoader
{
    /** Container parameter: whether a profile enables the pause (checked by {@see Compiler\AccountPausePass}). */
    public const ENABLED_PARAMETER = 'nowo_user_kit.account_pause.enabled';

    /** Container parameter: `account_pause_ui.require_recent_auth` (checked by {@see Compiler\AccountPausePass}). */
    public const RECENT_AUTH_PARAMETER = 'nowo_user_kit.account_pause.require_recent_auth';

    /** Personal data priorities (after the host sections and the built-in ones). */
    public const PERSONAL_DATA_PRIORITY = -150;

    /**
     * Prepends the FormKit profile of the pages (same profile as the session pages) when they are enabled.
     */
    public static function prepend(ContainerBuilder $container): void
    {
        $enabled = false;
        foreach ($container->getExtensionConfig(Configuration::ALIAS) as $config) {
            $ui = is_array($config['account_pause_ui'] ?? null) ? $config['account_pause_ui'] : [];
            if (array_key_exists('enabled', $ui)) {
                $enabled = $ui['enabled'] === true;
            }
        }
        if (!$enabled || !$container->hasExtension('nowo_form_kit')) {
            return;
        }
        foreach ($container->getExtensionConfig('nowo_form_kit') as $config) {
            if (is_array($config['profiles'] ?? null) && array_key_exists(SessionsLoader::FORM_KIT_PROFILE, $config['profiles'])) {
                return;
            }
        }
        $container->prependExtensionConfig('nowo_form_kit', ['profiles' => [SessionsLoader::FORM_KIT_PROFILE => SessionsLoader::formKitProfile()]]);
    }

    /**
     * @param array{enabled: mixed, path: string, require_recent_auth: mixed, after_resume_path: string, cancel_path: string|null, layout_template: string|null, templates: array<string, string|null>} $ui processed `account_pause_ui` (the switches are checked to be literal booleans)
     */
    public static function load(ContainerBuilder $container, ProfileRegistry $registry, array $ui, bool $personalData): void
    {
        $profiles = $registry->accountPauseProfiles();
        $enabled  = $profiles !== [];
        foreach (['enabled' => $ui['enabled'], 'require_recent_auth' => $ui['require_recent_auth']] as $path => $value) {
            if (!is_bool($value)) {
                throw new InvalidConfigurationException(sprintf('nowo_user_kit.account_pause_ui.%s must be a literal boolean (true or false).', $path));
            }
        }
        $container->setParameter(self::ENABLED_PARAMETER, $enabled);
        /* @var array{enabled: bool, path: string, require_recent_auth: bool, after_resume_path: string, cancel_path: string|null, layout_template: string|null, templates: array<string, string|null>} $ui */
        $container->setParameter(self::RECENT_AUTH_PARAMETER, $enabled && $ui['enabled'] && $ui['require_recent_auth']);

        // Always registered (routing.loader): without the feature the loader mounts nothing.
        $container->setDefinition(AccountPauseRouteLoader::class, (new Definition(AccountPauseRouteLoader::class, [$enabled && $ui['enabled'], $ui['path']]))
            ->addTag('routing.loader'));

        if (!$enabled) {
            return;
        }

        $doctrine = new Reference('doctrine');
        if (!$container->hasDefinition(CommitQueue::class)) {
            SessionsLoader::registerCommitQueue($container, $doctrine);
        }
        $container->setDefinition(DoctrineAccountPauseStore::class, new Definition(DoctrineAccountPauseStore::class, [
            $doctrine,
            new Reference(ProfileRegistry::class),
            new Reference(UserKitTransactionRunner::class),
            new Reference(CommitQueue::class),
        ]));
        $container->setAlias(AccountPauseStoreInterface::class, DoctrineAccountPauseStore::class);

        $dispatcher = new Reference('event_dispatcher', ContainerInterface::NULL_ON_INVALID_REFERENCE);
        $container->setDefinition(AccountPauseManager::class, new Definition(AccountPauseManager::class, [
            new Reference(ProfileRegistry::class),
            new Reference(AccountPauseStoreInterface::class),
            new Reference(ClockInterface::class),
            new Reference(SessionInvalidatorInterface::class),
            new Reference(UserSessionsInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $dispatcher,
            new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]));
        $container->setAlias(AccountPauseManagerInterface::class, AccountPauseManager::class)->setPublic(true);
        $container->setDefinition(AccountPauseGuard::class, new Definition(AccountPauseGuard::class, [
            new Reference(AccountPauseManagerInterface::class),
            new Reference('security.token_storage', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference(AccountPauseStoreInterface::class),
        ]))->setPublic(true);
        if ($container->hasDefinition(OwnerImages::class)) {
            // UserKit's own profile writes refuse a paused actor (PAUSE_001).
            $container->getDefinition(OwnerImages::class)->setArgument(10, new Reference(AccountPauseGuard::class));
        }
        $container->setDefinition(AccountPauseVoter::class, (new Definition(AccountPauseVoter::class, [new Reference(AccountPauseManagerInterface::class)]))
            ->addTag('security.voter'));

        $container->setDefinition(PausedAccountListener::class, (new Definition(PausedAccountListener::class, [
            new Reference(AccountPauseManagerInterface::class),
            new Reference(ProfileRegistry::class),
            new Reference(AccountPauseStoreInterface::class),
            new Reference('security.token_storage'),
            new Reference('security.helper', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference('router', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            new Reference(PausedRequestPolicyInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            $dispatcher,
            [AccountPausePages::ROUTE_PAUSE, AccountPausePages::ROUTE_RESUME],
        ]))
            ->addTag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onKernelRequest', 'priority' => PausedAccountListener::PRIORITY])
            ->addTag('kernel.event_listener', ['event' => KernelEvents::EXCEPTION, 'method' => 'onKernelException', 'priority' => 8]));

        $container->setDefinition(SweepPausesCommand::class, (new Definition(SweepPausesCommand::class, [new Reference(AccountPauseManagerInterface::class), $profiles]))
            ->addTag('console.command', ['command' => SweepPausesCommand::NAME]));

        if ($personalData) {
            $container->setDefinition(AccountPauseExportProvider::class, (new Definition(AccountPauseExportProvider::class, [new Reference(AccountPauseManagerInterface::class)]))
                ->addTag(NowoUserKitExtension::TAG_EXPORT_PROVIDER, ['priority' => self::PERSONAL_DATA_PRIORITY]));
            $container->setDefinition(AccountPauseEraser::class, (new Definition(AccountPauseEraser::class, [new Reference(AccountPauseManagerInterface::class)]))
                ->addTag(NowoUserKitExtension::TAG_ERASER, ['priority' => self::PERSONAL_DATA_PRIORITY]));
        }

        if ($ui['enabled']) {
            self::registerUi($container, $ui);
        }
    }

    /**
     * @param array{enabled: bool, path: string, require_recent_auth: bool, after_resume_path: string, cancel_path: string|null, layout_template: string|null, templates: array<string, string|null>} $ui
     */
    private static function registerUi(ContainerBuilder $container, array $ui): void
    {
        $container->setDefinition(AccountPausePages::class, new Definition(AccountPausePages::class, [
            new Reference('router'),
            new Reference(CsrfOnlyFormFactory::class),
            $ui['layout_template'],
            array_filter($ui['templates'], static fn (?string $t): bool => is_string($t) && $t !== ''),
        ]));
        // REQ-SF-004 rule 7: routes only from the nowo_user_kit_account_pause loader (not autoconfigured).
        $container->setDefinition(AccountPauseController::class, (new Definition(AccountPauseController::class, [
            '$pauses'            => new Reference(AccountPauseManagerInterface::class),
            '$pages'             => new Reference(AccountPausePages::class),
            '$profiles'          => new Reference(ProfileRegistry::class),
            '$tokens'            => new Reference('security.token_storage'),
            '$requests'          => new Reference('request_stack'),
            '$recentAuth'        => new Reference(RecentAuthenticationCheckerInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            '$requireRecentAuth' => $ui['require_recent_auth'],
            '$afterResumePath'   => $ui['after_resume_path'],
            '$cancelPath'        => $ui['cancel_path'],
            '$translator'        => new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))
            ->setAutowired(true)
            ->setAutoconfigured(false)
            ->setPublic(true)
            ->addTag('controller.service_arguments')
            ->addTag('container.service_subscriber'));
    }
}
