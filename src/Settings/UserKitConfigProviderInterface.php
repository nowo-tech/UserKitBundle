<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Settings;

use Nowo\UserKitBundle\Presence\UserPresenceResolver;

/**
 * Source of the runtime settings of the bundle (1.26, REQ-RUNTIME-004): the online threshold. The full list, env-only
 * settings included, is {@see UserKitSettings::SETTINGS}.
 *
 * {@see UserPresenceResolver} asks the port on every call, never once when the container is
 * built, so a value changed in the database applies to the next call without a cache clear or a worker restart. The
 * returned {@see UserKitConfig} validates every value itself: an implementation is never trusted.
 *
 * Default implementations: {@see ConfiguredUserKitConfigProvider} (no override: the profile configuration, the 1.25
 * behaviour) and, when the host sets `runtime_settings.source: instance_settings`,
 * {@see InstanceSettingsUserKitConfigProvider} (the `user_kit` Instance Settings section). A host serves the settings
 * from its own store by aliasing this interface to its service. An implementation must be worker-safe: do not memoize
 * across requests, or reset the memo with `kernel.reset`.
 */
interface UserKitConfigProviderInterface
{
    /**
     * Effective settings for a call happening now.
     */
    public function current(): UserKitConfig;
}
