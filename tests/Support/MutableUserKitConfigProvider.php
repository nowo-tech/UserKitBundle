<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Support;

use Nowo\UserKitBundle\Settings\UserKitConfig;
use Nowo\UserKitBundle\Settings\UserKitConfigProviderInterface;

/**
 * Host-style provider whose value changes while the container stays alive (REQ-RUNTIME-004 worker tests).
 */
final class MutableUserKitConfigProvider implements UserKitConfigProviderInterface
{
    public function __construct(
        public UserKitConfig $config = new UserKitConfig(),
    ) {
    }

    public function current(): UserKitConfig
    {
        return $this->config;
    }
}
