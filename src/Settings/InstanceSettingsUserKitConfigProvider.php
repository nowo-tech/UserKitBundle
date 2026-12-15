<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Settings;

use Nowo\InstanceSettingsBundle\Settings\InstanceSettingsInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * {@see UserKitConfigProviderInterface} over the `user_kit` Instance Settings section
 * ({@see UserKitRuntimeSettingsSection}); a field left empty, or holding a value {@see UserKitConfig} cannot use, means
 * "no override": the profile configuration applies. Selected with `runtime_settings.source: instance_settings`.
 *
 * Only the runtime keys of {@see UserKitSettings::runtimeKeys()} are read: an env-only setting is never taken from the
 * database.
 *
 * Reads the store on every call and keeps nothing (Instance Settings memoizes per request and clears its memo when a
 * section is saved), so a saved value applies to the next call, in FPM and in worker mode. A store that cannot be read
 * never breaks a page: the profile configuration applies and a warning without any value is logged.
 */
final readonly class InstanceSettingsUserKitConfigProvider implements UserKitConfigProviderInterface
{
    /**
     * @param InstanceSettingsInterface $settings Instance Settings (the `user_kit` section)
     * @param LoggerInterface|null $logger warnings without any stored value
     */
    public function __construct(
        private InstanceSettingsInterface $settings,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Stored values over the profile configuration.
     */
    public function current(): UserKitConfig
    {
        try {
            return new UserKitConfig($this->settings->getInt(UserKitSettings::SECTION . '.' . UserKitSettings::ONLINE_THRESHOLD));
        } catch (Throwable $e) {
            // The exception class only: a store error message is not needed and could quote a value.
            $this->logger?->warning('User Kit settings could not be read from the instance settings ({exception_class}); using the profile configuration.', ['exception_class' => $e::class]);

            return new UserKitConfig();
        }
    }
}
