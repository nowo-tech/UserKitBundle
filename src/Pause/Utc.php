<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/**
 * 1.25.0: the UTC convention of the pause columns. Doctrine's `datetime_immutable` keeps the wall clock only, so
 * UserKit writes UTC wall-clock values, truncated to the second (what every platform stores), and reads them back as
 * UTC whatever the PHP default time zone is.
 *
 * @internal
 */
final class Utc
{
    /**
     * The clock's current instant in UTC, truncated to the second.
     */
    public static function now(ClockInterface $clock): DateTimeImmutable
    {
        $now = $clock->now()->setTimezone(new DateTimeZone('UTC'));

        return $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s'));
    }

    /**
     * The stored wall-clock value read as UTC (null stays null).
     */
    public static function wallClock(?DateTimeImmutable $value): ?DateTimeImmutable
    {
        if (!$value instanceof DateTimeImmutable) {
            return null;
        }

        return new DateTimeImmutable($value->format('Y-m-d H:i:s'), new DateTimeZone('UTC'));
    }
}
