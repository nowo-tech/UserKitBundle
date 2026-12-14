<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Exception;

use DateTimeImmutable;
use RuntimeException;

/**
 * 1.25.0 (Q-UP-10): a pause was asked for an account that is already paused (code `PAUSE_002`, HTTP 409). The current
 * pause is kept as it is: resume first, or wait for its end.
 */
final class AccountAlreadyPausedException extends RuntimeException
{
    /** Stable error code of a second pause. */
    public const CODE = 'PAUSE_002';

    public function __construct(
        public readonly ?DateTimeImmutable $pausedUntil = null,
    ) {
        parent::__construct('The account is already paused.');
    }
}
