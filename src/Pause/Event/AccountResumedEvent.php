<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Event;

use DateTimeImmutable;

/**
 * 1.25.0: the owner ended a pause early (resume). Dispatched after the write committed; ids and instants only (UTC).
 * A pause that ends on its own dispatches {@see AccountPauseEndedEvent} instead.
 */
final readonly class AccountResumedEvent
{
    public function __construct(
        public string $userId,
        public string $profile,
        public DateTimeImmutable $resumedAt,
        public ?string $actorId = null,
    ) {
    }
}
