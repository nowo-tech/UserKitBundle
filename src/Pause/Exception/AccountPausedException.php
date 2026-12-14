<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Exception;

use DateTimeImmutable;
use Nowo\UserKitBundle\Pause\AccountPauseGuard;
use RuntimeException;

/**
 * 1.25.0: the account is paused (code `PAUSE_001`): a mutation or a route the pause does not allow. Thrown by
 * {@see AccountPauseGuard::assertActive()}; the request gate answers it with a 403 problem
 * (JSON) or a redirect to the resume page (HTML).
 */
final class AccountPausedException extends RuntimeException
{
    /** Stable error code of a paused account. */
    public const CODE = 'PAUSE_001';

    public function __construct(
        public readonly ?DateTimeImmutable $pausedUntil = null,
        string $message = 'The account is paused.',
    ) {
        parent::__construct($message);
    }
}
