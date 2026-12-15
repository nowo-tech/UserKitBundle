<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\DependencyInjection;

use InvalidArgumentException;
use Nowo\InstanceSettingsBundle\NowoInstanceSettingsBundle;
use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Nowo\UserKitBundle\DependencyInjection\Compiler\ConflictResponsePass;
use Nowo\UserKitBundle\Doctrine\UserKitExactKeyColumns;
use Nowo\UserKitBundle\EventListener\AccountDisabledListener;
use Nowo\UserKitBundle\EventSubscriber\LastActivitySubscriber;
use Nowo\UserKitBundle\PersonalData\Eraser\LastActivityEraser;
use Nowo\UserKitBundle\PersonalData\Eraser\ProductTourEraser;
use Nowo\UserKitBundle\PersonalData\Eraser\UiPreferencesEraser;
use Nowo\UserKitBundle\PersonalData\ErasureGuardInterface;
use Nowo\UserKitBundle\PersonalData\PersonalDataEraserInterface;
use Nowo\UserKitBundle\PersonalData\PersonalDataExportProviderInterface;
use Nowo\UserKitBundle\PersonalData\Provider\AccountStatusExportProvider;
use Nowo\UserKitBundle\PersonalData\Provider\LastActivityExportProvider;
use Nowo\UserKitBundle\PersonalData\Provider\ProductTourExportProvider;
use Nowo\UserKitBundle\PersonalData\Provider\UiPreferencesExportProvider;
use Nowo\UserKitBundle\Profile\ProfileRegistry;
use Nowo\UserKitBundle\Security\AccountStatusUserChecker;
use Nowo\UserKitBundle\Sessions\Transaction\CommitQueue;
use Nowo\UserKitBundle\Settings\ConfiguredUserKitConfigProvider;
use Nowo\UserKitBundle\Settings\InstanceSettingsUserKitConfigProvider;
use Nowo\UserKitBundle\Settings\UserKitConfigProviderInterface;
use Nowo\UserKitBundle\Settings\UserKitRuntimeSettingsSection;
use Nowo\UserKitBundle\Twig\UiPreferencesExtension;
use Nowo\UserKitBundle\Twig\UserPresenceExtension;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Twig\Extension\AbstractExtension;

use function count;
use function interface_exists;
use function is_array;
use function is_string;
use function sprintf;

/**
 * Loads the bundle services and exposes the processed configuration as container parameters.
 */
final class NowoUserKitExtension extends Extension implements PrependExtensionInterface
{
    public const TAG_EXPORT_PROVIDER = 'nowo_user_kit.personal_data.export_provider';

    public const TAG_ERASER = 'nowo_user_kit.personal_data.eraser';

    public const TAG_ERASURE_GUARD = 'nowo_user_kit.personal_data.erasure_guard';

    /**
     * Build-time parameter (dot prefix: removed from the compiled container) holding the AuthKit
     * user class read from the raw `nowo_auth_kit` configuration in {@see prepend()}.
     *
     * prepend() runs for every extension before any load(), so this does not depend on whether
     * AuthKitBundle is registered before or after this bundle.
     */
    private const AUTH_KIT_USER_CLASS_PARAMETER = '.nowo_user_kit.auth_kit_user_class';

    /**
     * @param string $instanceSettingsInterface InstanceSettings interface to probe (tests pass another one)
     */
    public function __construct(
        private readonly string $instanceSettingsInterface = InstanceSettingsInterface::class,
    ) {
    }

    /**
     * Captures the AuthKit user class from its raw configuration (independent of bundle order) and prepends the
     * session registry mapping / FormKit profile.
     */
    public function prepend(ContainerBuilder $container): void
    {
        $userClass = $this->findAuthKitUserClass($container);
        if ($userClass !== null) {
            $container->setParameter(self::AUTH_KIT_USER_CLASS_PARAMETER, $userClass);
        }

        SessionsLoader::prepend($container);
        OwnerImagesLoader::prepend($container);
        AccountPauseLoader::prepend($container);
    }

    /**
     * Processes the configuration, registers parameters and removes the services of disabled features.
     */
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config        = $this->processConfiguration($configuration, $configs);

        $defaultProfileName = $config['default_profile'];
        if (!isset($config['profiles'][$defaultProfileName])) {
            throw new InvalidArgumentException(sprintf('The "nowo_user_kit.default_profile" value "%s" does not match any configured profile.', $defaultProfileName));
        }

        $profiles = $config['profiles'];
        $this->resolveMissingUserClasses($profiles, $defaultProfileName, $container);
        $this->assertUniqueUserClasses($profiles);

        $defaultProfile = $profiles[$defaultProfileName];

        $container->setParameter('nowo_user_kit.default_profile', $defaultProfileName);
        $container->setParameter('nowo_user_kit.profiles', $profiles);
        $container->setParameter('nowo_user_kit.user_class', $defaultProfile['user_class']);
        $container->setParameter('nowo_user_kit.account_status', $defaultProfile['account_status']);
        $container->setParameter('nowo_user_kit.account_status.field', $defaultProfile['account_status']['field']);
        $container->setParameter('nowo_user_kit.last_activity', $defaultProfile['last_activity']);
        $container->setParameter('nowo_user_kit.last_activity.field', $defaultProfile['last_activity']['field']);
        $container->setParameter('nowo_user_kit.last_activity.online_threshold', $defaultProfile['last_activity']['online_threshold']);
        $container->setParameter('nowo_user_kit.last_activity.update_throttle', $defaultProfile['last_activity']['update_throttle']);
        $container->setParameter('nowo_user_kit.twig', $config['twig']);
        $container->setParameter(ConflictResponsePass::PARAMETER, $config['conflict_response']);

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.yaml');
        /** @var array{source: string} $runtimeSettings */
        $runtimeSettings = $config['runtime_settings'];
        $this->registerConfigProvider($container, $runtimeSettings['source']);

        $registry = new ProfileRegistry($profiles, $defaultProfileName);

        if (!$registry->hasAccountStatusEnabled()) {
            $container->removeDefinition(AccountStatusUserChecker::class);
        }

        if (!$registry->hasLastActivityEnabled()) {
            $container->removeDefinition(LastActivitySubscriber::class);
        }

        if (!$registry->hasSessionInvalidationEnabled()) {
            $container->removeDefinition(AccountDisabledListener::class);
        } else {
            $this->attachAccountDisabledListener($profiles, $container);
        }

        $this->loadPersonalData($config['personal_data'], $loader, $container);
        SessionsLoader::load($container, $config['sessions'], $profiles, $config['personal_data']['enabled']);
        // Audit QJ-M1: the bare identifier is a subject id for one user class only; with several profiles, configure it.
        $profileUserClass = count($profiles) === 1 ? (string) $defaultProfile['user_class'] : null;
        OwnerImagesLoader::load($container, $config['owner_images'], $config['twig'], $config['personal_data']['enabled'], $profileUserClass);
        AccountPauseLoader::load($container, $registry, $config['account_pause_ui'], $config['personal_data']['enabled']);
        if ($config['personal_data']['enabled'] && !$container->hasDefinition(CommitQueue::class)) {
            // 1.22.0: AccountErasedEvent waits for the outermost commit of the application's transaction, also without the
            // session registry and the owner images.
            SessionsLoader::registerCommitQueue($container, new Reference('doctrine'));
        }

        // REQ-SEC-006: the bundle's own declaration of its identity / access-key columns. Autoconfigured, so
        // MigrationsKit tags it (nowo:migrations:check-key-collations) with no registration by the host; the features
        // that are off declare their columns inactive rather than omitting them.
        $ownerImages = $config['owner_images'];
        // Same rules as SessionsLoader / OwnerImagesLoader: the table exists only when the host names no store of its own
        // (null or '' map the bundle's default entity). ZCJ-UK-L1, ZCJ-UK-I1.
        $epochStore   = $config['sessions']['remember_me_epoch']['store'] ?? null;
        $pointerStore = $ownerImages['pointer_store'] ?? null;
        $container->setDefinition(UserKitExactKeyColumns::class, (new Definition(UserKitExactKeyColumns::class, [
            (string) $config['sessions']['doctrine']['table_prefix'],
            $config['sessions']['enabled'] === true,
            $config['sessions']['remember_me_epoch']['enabled'] === true && (!is_string($epochStore) || $epochStore === ''),
            $ownerImages['enabled'] === true && (!is_string($pointerStore) || $pointerStore === ''),
        ]))->setAutoconfigured(true));

        if (!$config['twig'] || !class_exists(AbstractExtension::class)) {
            $container->removeDefinition(UserPresenceExtension::class);
            $container->removeDefinition(UiPreferencesExtension::class);
        }
    }

    /**
     * @param array{enabled: bool, schema: string, version: int, builtin_providers: bool, builtin_erasers: bool} $config
     */
    private function loadPersonalData(array $config, YamlFileLoader $loader, ContainerBuilder $container): void
    {
        $container->setParameter('nowo_user_kit.personal_data.enabled', $config['enabled']);
        if (!$config['enabled']) {
            return;
        }

        $container->setParameter('nowo_user_kit.personal_data.schema', $config['schema']);
        $container->setParameter('nowo_user_kit.personal_data.version', $config['version']);

        $container->registerForAutoconfiguration(PersonalDataExportProviderInterface::class)->addTag(self::TAG_EXPORT_PROVIDER);
        $container->registerForAutoconfiguration(PersonalDataEraserInterface::class)->addTag(self::TAG_ERASER);
        $container->registerForAutoconfiguration(ErasureGuardInterface::class)->addTag(self::TAG_ERASURE_GUARD);

        $loader->load('personal_data.yaml');

        if (!$config['builtin_providers']) {
            foreach ([AccountStatusExportProvider::class, LastActivityExportProvider::class, UiPreferencesExportProvider::class, ProductTourExportProvider::class] as $id) {
                $container->removeDefinition($id);
            }
        }

        if (!$config['builtin_erasers']) {
            foreach ([LastActivityEraser::class, UiPreferencesEraser::class, ProductTourEraser::class] as $id) {
                $container->removeDefinition($id);
            }
        }
    }

    /**
     * Returns the configuration alias `nowo_user_kit`.
     */
    /**
     * 1.26 (REQ-RUNTIME-004): the settings port. {@see ConfiguredUserKitConfigProvider} overrides nothing; with
     * `runtime_settings.source: instance_settings` the Instance Settings provider and its `user_kit` section are
     * registered instead. The alias is set here, so a host alias in its own services wins.
     */
    private function registerConfigProvider(ContainerBuilder $container, string $source): void
    {
        $container->setDefinition(ConfiguredUserKitConfigProvider::class, new Definition(ConfiguredUserKitConfigProvider::class));
        $default = ConfiguredUserKitConfigProvider::class;
        if ($source === 'instance_settings') {
            if (!interface_exists($this->instanceSettingsInterface)) {
                throw new InvalidConfigurationException('nowo_user_kit.runtime_settings.source is "instance_settings", but nowo-tech/instance-settings-bundle is not installed. Install and enable it, or use source "config".');
            }
            $container->setDefinition(InstanceSettingsUserKitConfigProvider::class, new Definition(InstanceSettingsUserKitConfigProvider::class, [
                new Reference(InstanceSettingsInterface::class),
                new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]));
            $container->setDefinition(UserKitRuntimeSettingsSection::class, (new Definition(UserKitRuntimeSettingsSection::class))->addTag(NowoInstanceSettingsBundle::SECTION_TAG));
            $default = InstanceSettingsUserKitConfigProvider::class;
        }
        $container->setAlias(UserKitConfigProviderInterface::class, $default)->setPublic(true);
    }

    public function getAlias(): string
    {
        return Configuration::ALIAS;
    }

    /**
     * Attaches the Doctrine entity listener to the user class of every profile that enables
     * `invalidate_sessions_on_disable` (an entity listener without `entity` is never attached).
     *
     * @param array<string, array<string, mixed>> $profiles
     */
    private function attachAccountDisabledListener(array $profiles, ContainerBuilder $container): void
    {
        $definition = $container->getDefinition(AccountDisabledListener::class);

        foreach ($profiles as $profile) {
            if (true !== ($profile['account_status']['invalidate_sessions_on_disable'] ?? false)) {
                continue;
            }

            $definition->addTag('doctrine.orm.entity_listener', [
                'event'  => 'postUpdate',
                'entity' => $profile['user_class'],
                'lazy'   => true,
                'method' => 'postUpdate',
            ]);
        }
    }

    /**
     * Reads the default-profile user class from the raw (unprocessed) AuthKit configuration.
     * Later configuration files win, mirroring how Symfony merges them.
     */
    private function findAuthKitUserClass(ContainerBuilder $container): ?string
    {
        foreach (array_reverse($container->getExtensionConfig('nowo_auth_kit')) as $authConfig) {
            $candidate = $authConfig['user_class'] ?? null;
            if (!is_string($candidate) && is_array($authConfig['profiles'] ?? null) && $authConfig['profiles'] !== []) {
                $profileName = $authConfig['default_profile'] ?? array_key_first($authConfig['profiles']);
                $profile     = $authConfig['profiles'][$profileName] ?? null;
                $candidate   = is_array($profile) ? ($profile['user_class'] ?? null) : null;
            }

            if (is_string($candidate) && $candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<string, array<string, mixed>> $profiles
     */
    private function resolveMissingUserClasses(array &$profiles, string $defaultProfileName, ContainerBuilder $container): void
    {
        if ('' !== ($profiles[$defaultProfileName]['user_class'] ?? '')) {
            return;
        }

        if ($container->hasParameter(self::AUTH_KIT_USER_CLASS_PARAMETER)) {
            $profiles[$defaultProfileName]['user_class'] = $container->getParameter(self::AUTH_KIT_USER_CLASS_PARAMETER);

            return;
        }

        // Legacy fallback: parameter set by AuthKit when it happened to be loaded first (or by the app).
        if ($container->hasParameter('nowo_auth_kit.user_class')) {
            $profiles[$defaultProfileName]['user_class'] = $container->getParameter('nowo_auth_kit.user_class');

            return;
        }

        throw new InvalidArgumentException(sprintf('The "nowo_user_kit.profiles.%s.user_class" configuration value is required.', $defaultProfileName));
    }

    /**
     * @param array<string, array<string, mixed>> $profiles
     */
    private function assertUniqueUserClasses(array $profiles): void
    {
        $seen = [];

        foreach ($profiles as $name => $profile) {
            if ('' === ($profile['user_class'] ?? '')) {
                throw new InvalidArgumentException(sprintf('The "nowo_user_kit.profiles.%s.user_class" configuration value is required.', $name));
            }

            $userClass = $profile['user_class'];
            if (isset($seen[$userClass])) {
                throw new InvalidArgumentException(sprintf('Duplicate user_class "%s" in profiles "%s" and "%s".', $userClass, $seen[$userClass], $name));
            }

            $seen[$userClass] = $name;
        }
    }
}
