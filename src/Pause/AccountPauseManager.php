<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

use DateTimeImmutable;
use Nowo\UserKitBundle\Model\PausableAccountInterface;
use Nowo\UserKitBundle\Pause\Event\AccountPausedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountPauseEndedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountResumedEvent;
use Nowo\UserKitBundle\Pause\Exception\AccountAlreadyPausedException;
use Nowo\UserKitBundle\Pause\Exception\AccountPauseUnavailableException;
use Nowo\UserKitBundle\Profile\ProfileRegistry;
use Nowo\UserKitBundle\Profile\ProfileSettings;
use Nowo\UserKitBundle\Session\SessionInvalidatorInterface;
use Nowo\UserKitBundle\Sessions\Model\RevocationReason;
use Nowo\UserKitBundle\Sessions\UserSessionsInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function max;

/**
 * 1.25.0: default {@see AccountPauseManagerInterface}.
 *
 * Writes (REQ-RUNTIME-003, docs/CONCURRENCY.md): each one is a single conditional `UPDATE` of the user's row through the
 * {@see AccountPauseStoreInterface} (retried on a deadlock or lock wait, `CONFLICT_001` after the last attempt); the row
 * lock serialises a pause and a resume of the same account, so exactly one of them takes effect, and only the request
 * whose write changed the row runs the effects (session revocation, events) — after the commit of the application's
 * transaction when one is open. The application's entity manager is never flushed, cleared or reset.
 *
 * Sessions (Q-UP-3, Q-UP-4): every session of the user is revoked, the current one included, through the session
 * registry (`account_changed`, custom reason {@see self::REVOCATION_REASON}, remember-me epoch bumped) or, without the
 * registry, through the profile's {@see SessionInvalidatorInterface} (the container refuses a configuration with
 * neither).
 *
 * Stateless: nothing is memoised across calls (FrankenPHP worker mode, kernel reset off).
 */
final readonly class AccountPauseManager implements AccountPauseManagerInterface
{
    /** Custom revocation reason of a pause (`sessions.signed_out.account_paused`); an enum case only in 2.0 (Q-UP-6). */
    public const REVOCATION_REASON = 'account_paused';

    public function __construct(
        private ProfileRegistry $profiles,
        private AccountPauseStoreInterface $store,
        private ClockInterface $clock,
        private SessionInvalidatorInterface $invalidator,
        private ?UserSessionsInterface $sessions = null,
        private ?EventDispatcherInterface $dispatcher = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function status(object $user): AccountPauseStatus
    {
        if (!$user instanceof PausableAccountInterface || !$this->settingsOf($user) instanceof AccountPauseSettings) {
            return AccountPauseStatus::active();
        }

        return $this->checked(AccountPauseStatus::at($user->getPausedAt(), $user->getPausedUntil(), Utc::now($this->clock)));
    }

    public function statusById(string $userId, ?string $profile = null): AccountPauseStatus
    {
        $settings = $profile === null ? $this->profiles->getDefault() : $this->profiles->getByName($profile);
        if ($userId === '' || $settings->accountPause?->enabled !== true) {
            return AccountPauseStatus::active();
        }

        $status = $this->store->read(new PauseSubject($settings->name, $userId))?->statusAt(Utc::now($this->clock));

        return $status instanceof AccountPauseStatus ? $this->checked($status) : AccountPauseStatus::active();
    }

    public function pause(object $user, PauseDuration|int $duration, ?object $actor = null): AccountPauseStatus
    {
        [$profile, $settings, $subject] = $this->target($user, $actor);
        $duration                       = PauseDuration::of($duration instanceof PauseDuration ? $duration->days : $duration, $settings->durations);
        $now                            = Utc::now($this->clock);
        $until                          = $duration->endsAt($now);
        // Audit QUA-10: a pause that ended on its own and was never cleared gets its AccountPauseEndedEvent first.
        if ($user instanceof PausableAccountInterface && AccountPauseStatus::at($user->getPausedAt(), $user->getPausedUntil(), $now)->isEnded()) {
            $this->endIfExpired($user);
        }

        if (!$this->store->markPaused($subject, $now, $until, $now)) {
            $running = $this->store->read($subject)?->pausedUntil;
            // Audit QUA-8: a repeat of a pause whose revocation failed signs the account out again (idempotent).
            // @igor-ignore - The store hands the closure to CommitQueue, which runs it at the next commit boundary and forgets it (cleared on rollback and on every request/console/Messenger reset).
            $this->store->afterCommit($subject, function () use ($user, $actor): void {
                $this->revokeSessions($user, $actor);
            });

            throw new AccountAlreadyPausedException($running);
        }
        // @igor-ignore - Writes the pause columns on the caller's own user entity; the store keeps nothing.
        $this->store->apply($user, $now, $until);
        $actorId = $this->actorId($actor);
        // @igor-ignore - The store hands the closure to CommitQueue, which runs it at the next commit boundary and forgets it (cleared on rollback and on every request/console/Messenger reset).
        $this->store->afterCommit($subject, function () use ($user, $actor, $profile, $subject, $now, $until, $duration, $actorId): void {
            $this->revokeSessions($user, $actor);
            $this->dispatcher?->dispatch(new AccountPausedEvent($subject->userId, $profile->name, $now, $until, $duration->days, $actorId));
        });

        return AccountPauseStatus::at($now, $until, $now);
    }

    public function resume(object $user, ?object $actor = null): bool
    {
        [$profile, , $subject] = $this->target($user, $actor);
        $now                   = Utc::now($this->clock);
        if (!$this->store->markResumed($subject, $now)) {
            // Not paused (any more): a pause that ended on its own is cleared here like on any request.
            $this->endIfExpired($user);

            return false;
        }
        // @igor-ignore - Writes the pause columns on the caller's own user entity; the store keeps nothing.
        $this->store->apply($user, null, null);
        $actorId = $this->actorId($actor);
        // @igor-ignore - The store hands the closure to CommitQueue, which runs it at the next commit boundary and forgets it (cleared on rollback and on every request/console/Messenger reset).
        $this->store->afterCommit($subject, function () use ($profile, $subject, $now, $actorId): void {
            $this->dispatcher?->dispatch(new AccountResumedEvent($subject->userId, $profile->name, $now, $actorId));
        });

        return true;
    }

    public function endIfExpired(object $user): bool
    {
        if (!$user instanceof PausableAccountInterface) {
            return false;
        }
        $profile = $this->profiles->resolveForObject($user);
        $userId  = $this->store->idOf($user);
        if (!$profile instanceof ProfileSettings || $profile->accountPause?->enabled !== true || $userId === null) {
            return false;
        }
        $now     = Utc::now($this->clock);
        $status  = AccountPauseStatus::at($user->getPausedAt(), $user->getPausedUntil(), $now);
        $endedAt = $status->endedAt();
        if (!$endedAt instanceof DateTimeImmutable) {
            return false;
        }
        $subject = new PauseSubject($profile->name, $userId);
        // @igor-ignore - A conditional UPDATE of the user's row in the database; the store keeps nothing.
        if (!$this->store->clearExpired($subject, $now)) {
            return false;
        }
        // @igor-ignore - Writes the pause columns on the caller's own user entity; the store keeps nothing.
        $this->store->apply($user, null, null);
        $this->ended($subject, $endedAt);

        return true;
    }

    public function sweep(string $profile, int $limit = 500): int
    {
        $settings = $this->profiles->getByName($profile);
        if ($settings->accountPause?->enabled !== true) {
            return 0;
        }
        $now     = Utc::now($this->clock);
        $cleared = 0;
        foreach ($this->store->findExpired($settings->name, $now, max(1, $limit)) as $expired) {
            // @igor-ignore - A conditional UPDATE of the user's row in the database; the store keeps nothing.
            if ($this->store->clearExpired($expired->subject, $now)) {
                $this->ended($expired->subject, $expired->pausedUntil);
                ++$cleared;
            }
        }

        return $cleared;
    }

    /**
     * The profile, its pause settings and the subject of a self-service pause write.
     *
     * @return array{ProfileSettings, AccountPauseSettings, PauseSubject}
     */
    private function target(object $user, ?object $actor): array
    {
        $profile  = $this->profiles->resolveForObject($user);
        $settings = $profile?->accountPause;
        if (!$user instanceof PausableAccountInterface || !$profile instanceof ProfileSettings || !$settings instanceof AccountPauseSettings || !$settings->enabled) {
            throw new AccountPauseUnavailableException('The account pause is not enabled for this user.');
        }
        $userId = $this->store->idOf($user);
        if ($userId === null) {
            throw new AccountPauseUnavailableException('The user has no identifier.');
        }
        // Q-UP-8: self-service only. The actor is the same user (same class and identifier) or the application (null).
        if ($actor !== null && ($actor::class !== $user::class || $this->store->idOf($actor) !== $userId)) {
            throw new AccountPauseUnavailableException('Only the owner of the account can pause or resume it.');
        }

        return [$profile, $settings, new PauseSubject($profile->name, $userId)];
    }

    private function settingsOf(object $user): ?AccountPauseSettings
    {
        $settings = $this->profiles->resolveForObject($user)?->accountPause;

        return $settings instanceof AccountPauseSettings && $settings->enabled ? $settings : null;
    }

    private function actorId(?object $actor): ?string
    {
        return $actor === null ? null : $this->store->idOf($actor);
    }

    /**
     * Signs every session of the account out. The pause is committed already: a failure is logged, never thrown
     * (audit QUA-8), so the request still signs its own browser out; a repeated pause runs the revocation again.
     */
    private function revokeSessions(object $user, ?object $actor): void
    {
        try {
            if ($this->sessions instanceof UserSessionsInterface) {
                $this->sessions->revokeAll($user, $actor, RevocationReason::AccountChanged, null, self::REVOCATION_REASON);

                return;
            }
            $this->invalidator->invalidateSessionsForUser($user);
        } catch (Throwable $e) {
            $this->logger?->error('UserKit: the sessions of a paused account could not be revoked; pausing again retries the revocation.', ['exception_class' => $e::class]);
        }
    }

    /**
     * Logs an inconsistent pause row (audit QUA-6); the status still reads paused until its end.
     */
    private function checked(AccountPauseStatus $status): AccountPauseStatus
    {
        if ($status->isInconsistent()) {
            $this->logger?->warning('UserKit: an account pause row ends before it starts; it is read as paused until its end.');
        }

        return $status;
    }

    private function ended(PauseSubject $subject, DateTimeImmutable $endedAt): void
    {
        // @igor-ignore - The store hands the closure to CommitQueue, which runs it at the next commit boundary and forgets it (cleared on rollback and on every request/console/Messenger reset).
        $this->store->afterCommit($subject, function () use ($subject, $endedAt): void {
            $this->dispatcher?->dispatch(new AccountPauseEndedEvent($subject->userId, $subject->profile, $endedAt));
        });
    }
}
