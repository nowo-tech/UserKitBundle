<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

use DateTimeImmutable;

/**
 * 1.25.0: the stored pause instants of one account (UTC), as read by {@see AccountPauseStoreInterface::read()}.
 */
final readonly class PauseRecord
{
    public function __construct(
        public ?DateTimeImmutable $pausedAt,
        public ?DateTimeImmutable $pausedUntil,
    ) {
    }

    /**
     * The status of this record at `$now`.
     */
    public function statusAt(DateTimeImmutable $now): AccountPauseStatus
    {
        return AccountPauseStatus::at($this->pausedAt, $this->pausedUntil, $now);
    }
}
