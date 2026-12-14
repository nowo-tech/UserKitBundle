<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

use Nowo\UserKitBundle\Pause\Exception\AccountAlreadyPausedException;
use Nowo\UserKitBundle\Pause\Exception\AccountPauseUnavailableException;
use Nowo\UserKitBundle\Pause\Exception\InvalidPauseDurationException;

/**
 * 1.25.0: the account pause API (aliased to {@see AccountPauseManager}). Stateless: the status is computed from the
 * user's stored instants and the clock on every call (FrankenPHP worker mode).
 */
interface AccountPauseManagerInterface
{
    /**
     * The pause status of a user now (active for users whose profile does not enable the pause).
     */
    public function status(object $user): AccountPauseStatus;

    /**
     * The pause status of an account by identifier (DDD hosts; reads the store). Null profile: the default profile.
     */
    public function statusById(string $userId, ?string $profile = null): AccountPauseStatus;

    /**
     * Pauses the account for `$duration` days (one of the profile's durations), then revokes every session of the user,
     * the current one included (Q-UP-3), and dispatches {@see Event\AccountPausedEvent}.
     *
     * @param object|null $actor who asked (null: the application itself); another user than `$user` is refused (Q-UP-8)
     *
     * @throws InvalidPauseDurationException when the duration is not configured
     * @throws AccountAlreadyPausedException when the account is already paused (Q-UP-10)
     * @throws AccountPauseUnavailableException when the account cannot be paused
     */
    public function pause(object $user, PauseDuration|int $duration, ?object $actor = null): AccountPauseStatus;

    /**
     * Ends a running pause early; the current session goes on. Returns false when the account was not paused (idempotent).
     *
     * @throws AccountPauseUnavailableException when the account cannot be paused
     */
    public function resume(object $user, ?object $actor = null): bool;

    /**
     * Clears the instants of a pause that ended on its own and dispatches {@see Event\AccountPauseEndedEvent}, once.
     */
    public function endIfExpired(object $user): bool;

    /**
     * Clears up to `$limit` pauses of the profile that ended on its own (`nowo:user-kit:pause:sweep`).
     *
     * @return int cleared pauses (an event each)
     */
    public function sweep(string $profile, int $limit = 500): int;
}
