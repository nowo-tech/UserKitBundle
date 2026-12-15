<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Settings;

/**
 * {@see UserKitConfigProviderInterface} that overrides nothing: every setting comes from the profile configuration
 * (and the `%env()%` values in it), the 1.25 behaviour. The default unless the host opts in to
 * `runtime_settings.source: instance_settings` or aliases the port to its own provider.
 *
 * Immutable and stateless: worker-safe.
 */
final readonly class ConfiguredUserKitConfigProvider implements UserKitConfigProviderInterface
{
    private UserKitConfig $config;

    public function __construct()
    {
        $this->config = new UserKitConfig();
    }

    /**
     * No override.
     */
    public function current(): UserKitConfig
    {
        return $this->config;
    }
}
