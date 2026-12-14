<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Event;

use DateTimeImmutable;

/**
 * 1.25.0: a pause ended on its own and its columns were cleared, by the first request of the account after the end
 * (`account_pause.lazy_end`) or by `nowo:user-kit:pause:sweep`. Dispatched exactly once per pause (only the write that
 * cleared the row dispatches it); `endedAt` is the configured end, not the moment it was noticed.
 */
final readonly class AccountPauseEndedEvent
{
    public function __construct(
        public string $userId,
        public string $profile,
        public DateTimeImmutable $endedAt,
    ) {
    }
}
