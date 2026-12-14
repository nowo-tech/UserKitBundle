<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

use Closure;
use DateTimeImmutable;
use Nowo\UserKitBundle\Model\PausableAccountTrait;

/**
 * 1.25.0 port: where the pause instants live. The default {@see Doctrine\DoctrineAccountPauseStore} writes the
 * {@see PausableAccountTrait} columns of the profile's user class with conditional DQL
 * `UPDATE`s by id; a DDD host whose user model is not that entity aliases this interface to its own store.
 *
 * Every write is conditional (REQ-RUNTIME-003): it returns whether it changed the row, and only the caller whose write
 * changed it dispatches the event of that change. Writes never flush the application's unit of work.
 */
interface AccountPauseStoreInterface
{
    /**
     * The identifier of a user (a string), or null when it has none (not persisted yet, composite key).
     */
    public function idOf(object $user): ?string;

    /**
     * The stored instants of an account, or null when there is no such account.
     */
    public function read(PauseSubject $subject): ?PauseRecord;

    /**
     * Pauses the account when it is not paused at `$now` (`paused_until IS NULL OR paused_until <= :now`).
     *
     * @return bool false: already paused (nothing written)
     */
    public function markPaused(PauseSubject $subject, DateTimeImmutable $pausedAt, DateTimeImmutable $pausedUntil, DateTimeImmutable $now): bool;

    /**
     * Ends the pause early when it is still running at `$now` (`paused_until > :now`); clears both instants.
     *
     * @return bool false: not paused (never paused, resumed meanwhile, or ended on its own)
     */
    public function markResumed(PauseSubject $subject, DateTimeImmutable $now): bool;

    /**
     * Clears the instants of a pause that ended on its own (`paused_until <= :now`).
     *
     * @return bool false: nothing to clear (another request or the sweep cleared it, or it was resumed or paused again)
     */
    public function clearExpired(PauseSubject $subject, DateTimeImmutable $now): bool;

    /**
     * Up to `$limit` accounts of the profile whose pause ended on its own by `$now`, by identifier.
     *
     * @return list<ExpiredPause>
     */
    public function findExpired(string $profile, DateTimeImmutable $now, int $limit): array;

    /**
     * Mirrors a committed write on the loaded user object without writing anything (no later flush writes it again).
     */
    public function apply(object $user, ?DateTimeImmutable $pausedAt, ?DateTimeImmutable $pausedUntil): void;

    /**
     * Runs `$effect` once the write of `$subject` committed: at once when no transaction of the application is open,
     * else at its outermost commit (dropped on rollback).
     *
     * @param Closure(): void $effect
     */
    public function afterCommit(PauseSubject $subject, Closure $effect): void;
}
