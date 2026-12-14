<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

use DateTimeImmutable;

/**
 * 1.25.0: an account whose pause ended on its own and whose columns are not cleared yet
 * ({@see AccountPauseStoreInterface::findExpired()}).
 */
final readonly class ExpiredPause
{
    public function __construct(
        public PauseSubject $subject,
        public DateTimeImmutable $pausedUntil,
    ) {
    }
}
