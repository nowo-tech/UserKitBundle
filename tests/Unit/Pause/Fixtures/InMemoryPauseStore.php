<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Unit\Pause\Fixtures;

use Closure;
use DateTimeImmutable;
use Nowo\UserKitBundle\Pause\AccountPauseStoreInterface;
use Nowo\UserKitBundle\Pause\ExpiredPause;
use Nowo\UserKitBundle\Pause\PauseRecord;
use Nowo\UserKitBundle\Pause\PauseSubject;

use function count;

/**
 * A host store (DDD shape): rows by profile and id, the same conditional writes as the Doctrine store.
 */
final class InMemoryPauseStore implements AccountPauseStoreInterface
{
    /** @var array<string, array{?DateTimeImmutable, ?DateTimeImmutable}> */
    public array $rows = [];

    /** @var list<Closure(): void> */
    public array $held = [];

    public bool $hold = false;

    public function idOf(object $user): ?string
    {
        return $user instanceof PausableUser ? $user->id : null;
    }

    public function read(PauseSubject $subject): ?PauseRecord
    {
        $row = $this->rows[$subject->profile . '/' . $subject->userId] ?? null;

        return $row === null ? null : new PauseRecord($row[0], $row[1]);
    }

    public function markPaused(PauseSubject $subject, DateTimeImmutable $pausedAt, DateTimeImmutable $pausedUntil, DateTimeImmutable $now): bool
    {
        $key   = $subject->profile . '/' . $subject->userId;
        $until = $this->rows[$key][1] ?? null;
        if ($until !== null && $until > $now) {
            return false;
        }
        $this->rows[$key] = [$pausedAt, $pausedUntil];

        return true;
    }

    public function markResumed(PauseSubject $subject, DateTimeImmutable $now): bool
    {
        $key   = $subject->profile . '/' . $subject->userId;
        $until = $this->rows[$key][1] ?? null;
        if ($until === null || $until <= $now) {
            return false;
        }
        $this->rows[$key] = [null, null];

        return true;
    }

    public function clearExpired(PauseSubject $subject, DateTimeImmutable $now): bool
    {
        $key   = $subject->profile . '/' . $subject->userId;
        $until = $this->rows[$key][1] ?? null;
        if ($until === null || $until > $now) {
            return false;
        }
        $this->rows[$key] = [null, null];

        return true;
    }

    public function findExpired(string $profile, DateTimeImmutable $now, int $limit): array
    {
        $found = [];
        foreach ($this->rows as $key => [, $until]) {
            [$rowProfile, $id] = explode('/', $key, 2);
            if ($rowProfile === $profile && $until !== null && $until <= $now && count($found) < $limit) {
                $found[] = new ExpiredPause(new PauseSubject($profile, $id), $until);
            }
        }

        return $found;
    }

    public function apply(object $user, ?DateTimeImmutable $pausedAt, ?DateTimeImmutable $pausedUntil): void
    {
        if ($user instanceof PausableUser) {
            $user->pausedAt    = $pausedAt;
            $user->pausedUntil = $pausedUntil;
        }
    }

    public function afterCommit(PauseSubject $subject, Closure $effect): void
    {
        if ($this->hold) {
            $this->held[] = $effect;

            return;
        }
        $effect();
    }
}
