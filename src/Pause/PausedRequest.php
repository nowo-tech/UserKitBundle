<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

/**
 * 1.25.0: what {@see PausedRequestPolicyInterface} decides on: a main request of a paused account.
 */
final readonly class PausedRequest
{
    public function __construct(
        public ?string $routeName,
        public string $path,
        public string $method,
        public ?string $firewall,
        public string $profile,
    ) {
    }
}
