<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

use DateInterval;
use DateTimeImmutable;
use Nowo\UserKitBundle\Pause\Exception\InvalidPauseDurationException;

use function in_array;

/**
 * 1.25.0: a pause length in days, taken from the profile's configured set only (never free input).
 */
final readonly class PauseDuration
{
    /** Shortest configurable pause, in days. */
    public const MIN_DAYS = 1;

    /** Longest configurable pause, in days (ten years). */
    public const MAX_DAYS = 3650;

    private function __construct(
        public int $days,
    ) {
    }

    /**
     * The duration `$days`, when it is one of `$allowed` (the profile's `account_pause.durations`).
     *
     * @param list<int> $allowed
     *
     * @throws InvalidPauseDurationException when `$days` is not one of the allowed durations
     */
    public static function of(int $days, array $allowed): self
    {
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS || !in_array($days, $allowed, true)) {
            throw new InvalidPauseDurationException($days, $allowed);
        }

        return new self($days);
    }

    /**
     * The end of a pause started at `$start`: exactly `days × 24 h` later (no calendar or daylight-saving shift).
     */
    public function endsAt(DateTimeImmutable $start): DateTimeImmutable
    {
        return $start->add(new DateInterval('PT' . ($this->days * 86400) . 'S'));
    }
}
