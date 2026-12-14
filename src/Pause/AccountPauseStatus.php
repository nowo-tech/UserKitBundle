<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * 1.25.0: the pause status of an account, computed on read from the two stored instants and the clock (Q-UP-2: the
 * pause ends at the exact instant `pausedUntil`, UTC; no cron is needed). Immutable value object.
 */
final readonly class AccountPauseStatus
{
    private function __construct(
        public AccountPauseState $state,
        public ?DateTimeImmutable $pausedAt = null,
        public ?DateTimeImmutable $pausedUntil = null,
    ) {
    }

    /**
     * Not paused.
     */
    public static function active(): self
    {
        return new self(AccountPauseState::Active);
    }

    /**
     * Status of the stored instants at `$now`: no end ⇒ active; `now < pausedUntil` ⇒ paused; else ended (the pause
     * ended on its own at `pausedUntil`, the account is active).
     *
     * @throws InvalidArgumentException when the pause would end before it started (an inconsistent row)
     */
    public static function at(?DateTimeImmutable $pausedAt, ?DateTimeImmutable $pausedUntil, DateTimeImmutable $now): self
    {
        if (!$pausedUntil instanceof DateTimeImmutable) {
            return self::active();
        }
        if ($pausedAt instanceof DateTimeImmutable && $pausedAt > $pausedUntil) {
            throw new InvalidArgumentException('An account pause cannot end before it starts.');
        }

        return new self($now < $pausedUntil ? AccountPauseState::Paused : AccountPauseState::Ended, $pausedAt, $pausedUntil);
    }

    /**
     * Whether the account is paused now (sign-in allowed, everything else but the allowed routes blocked).
     */
    public function isPaused(): bool
    {
        return $this->state === AccountPauseState::Paused;
    }

    /**
     * Whether the pause ended on its own and its columns still have to be cleared.
     */
    public function isEnded(): bool
    {
        return $this->state === AccountPauseState::Ended;
    }

    /**
     * When the pause ended (ended status only).
     */
    public function endedAt(): ?DateTimeImmutable
    {
        return $this->isEnded() ? $this->pausedUntil : null;
    }
}
