<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Event;

use DateTimeImmutable;

/**
 * 1.25.0: an account was paused. Dispatched after the write committed and every session was revoked; carries ids and
 * instants only (UTC). Listen to it to revoke what UserKit does not own (API tokens, OAuth refresh tokens, trusted
 * devices), to show a "paused" badge to other members or to mute notifications.
 */
final readonly class AccountPausedEvent
{
    public function __construct(
        public string $userId,
        public string $profile,
        public DateTimeImmutable $pausedAt,
        public DateTimeImmutable $pausedUntil,
        public int $days,
        public ?string $actorId = null,
    ) {
    }
}
