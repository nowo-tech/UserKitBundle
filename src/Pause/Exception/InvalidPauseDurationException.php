<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Exception;

use InvalidArgumentException;

use function implode;
use function sprintf;

/**
 * 1.25.0: a pause length that is not one of the profile's `account_pause.durations`.
 */
final class InvalidPauseDurationException extends InvalidArgumentException
{
    /**
     * @param list<int> $allowed
     */
    public function __construct(
        public readonly int $days,
        public readonly array $allowed,
    ) {
        parent::__construct(sprintf('A pause of %d day(s) is not allowed (allowed: %s).', $days, implode(', ', $allowed)));
    }
}
