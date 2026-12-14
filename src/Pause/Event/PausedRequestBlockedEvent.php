<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Event;

/**
 * 1.25.0 (informational): the request gate refused a request of a paused account.
 */
final readonly class PausedRequestBlockedEvent
{
    public function __construct(
        public string $userId,
        public string $profile,
        public ?string $routeName,
    ) {
    }
}
