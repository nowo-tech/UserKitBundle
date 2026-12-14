<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Doctrine;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Nowo\UserKitBundle\Model\PausableAccountTrait;
use Nowo\UserKitBundle\Pause\AccountPauseStoreInterface;
use Nowo\UserKitBundle\Pause\ExpiredPause;
use Nowo\UserKitBundle\Pause\PauseRecord;
use Nowo\UserKitBundle\Pause\PauseSubject;
use Nowo\UserKitBundle\Pause\Utc;
use Nowo\UserKitBundle\Profile\ProfileRegistry;
use Nowo\UserKitBundle\Sessions\Transaction\CommitQueue;
use Nowo\UserKitBundle\Transaction\UserKitTransactionRunner;
use Stringable;

use function count;
use function is_array;
use function is_int;
use function is_string;
use function reset;
use function spl_object_id;
use function sprintf;

/**
 * 1.25.0: default {@see AccountPauseStoreInterface} on the profile's user entity, columns of
 * {@see PausableAccountTrait} (fields {@see self::FIELD_PAUSED_AT} and
 * {@see self::FIELD_PAUSED_UNTIL}).
 *
 * Every write is one conditional DQL `UPDATE` by identifier, run through {@see UserKitTransactionRunner::statement()}
 * (an autocommit statement that deadlocks or waits too long for a lock is run again, up to three attempts; inside the
 * application's transaction it is never replayed and surfaces as `CONFLICT_001`). The unit of work is never flushed:
 * {@see self::apply()} mirrors a committed write on the loaded entity and marks it as the original data, so a later
 * flush of the application does not write it again (same technique as the last activity). Stateless.
 */
final readonly class DoctrineAccountPauseStore implements AccountPauseStoreInterface
{
    public const FIELD_PAUSED_AT = 'pausedAt';

    public const FIELD_PAUSED_UNTIL = 'pausedUntil';

    public function __construct(
        private ManagerRegistry $doctrine,
        private ProfileRegistry $profiles,
        private ?UserKitTransactionRunner $runner = null,
        private ?CommitQueue $commits = null,
    ) {
    }

    public function idOf(object $user): ?string
    {
        $manager = $this->doctrine->getManagerForClass($user::class);
        if (!$manager instanceof EntityManagerInterface) {
            return null;
        }
        $ids = $manager->getClassMetadata($user::class)->getIdentifierValues($user);
        if (count($ids) !== 1) {
            return null;
        }
        $id = reset($ids);
        if (is_int($id) || (is_string($id) && $id !== '')) {
            return (string) $id;
        }

        return $id instanceof Stringable && (string) $id !== '' ? (string) $id : null;
    }

    public function read(PauseSubject $subject): ?PauseRecord
    {
        [$manager, $metadata, $idField] = $this->target($subject->profile);
        $row                            = $manager->createQueryBuilder()
            ->select(sprintf('u.%s AS pausedAt, u.%s AS pausedUntil', self::FIELD_PAUSED_AT, self::FIELD_PAUSED_UNTIL))
            ->from($metadata->getName(), 'u')
            ->where(sprintf('u.%s = :id', $idField))
            ->setParameter('id', $subject->userId)
            ->getQuery()
            ->getOneOrNullResult(Query::HYDRATE_ARRAY);
        if (!is_array($row)) {
            return null;
        }

        return new PauseRecord($this->instant($row['pausedAt'] ?? null), $this->instant($row['pausedUntil'] ?? null));
    }

    public function markPaused(PauseSubject $subject, DateTimeImmutable $pausedAt, DateTimeImmutable $pausedUntil, DateTimeImmutable $now): bool
    {
        return $this->update($subject, $pausedAt, $pausedUntil, sprintf('(u.%1$s IS NULL OR u.%1$s <= :now)', self::FIELD_PAUSED_UNTIL), $now);
    }

    public function markResumed(PauseSubject $subject, DateTimeImmutable $now): bool
    {
        return $this->update($subject, null, null, sprintf('u.%s > :now', self::FIELD_PAUSED_UNTIL), $now);
    }

    public function clearExpired(PauseSubject $subject, DateTimeImmutable $now): bool
    {
        return $this->update($subject, null, null, sprintf('u.%s <= :now', self::FIELD_PAUSED_UNTIL), $now);
    }

    public function findExpired(string $profile, DateTimeImmutable $now, int $limit): array
    {
        [$manager, $metadata, $idField] = $this->target($profile);
        $rows                           = $manager->createQueryBuilder()
            ->select(sprintf('u.%s AS id, u.%s AS pausedUntil', $idField, self::FIELD_PAUSED_UNTIL))
            ->from($metadata->getName(), 'u')
            ->where(sprintf('u.%s <= :now', self::FIELD_PAUSED_UNTIL))
            ->orderBy('u.' . $idField, 'ASC')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        $expired = [];
        foreach ($rows as $row) {
            $until = $this->instant($row['pausedUntil'] ?? null);
            $id    = $row['id'] ?? null;
            if ($until instanceof DateTimeImmutable && (is_int($id) || (is_string($id) && $id !== '') || ($id instanceof Stringable && (string) $id !== ''))) {
                $expired[] = new ExpiredPause(new PauseSubject($profile, (string) $id), $until);
            }
        }

        return $expired;
    }

    public function apply(object $user, ?DateTimeImmutable $pausedAt, ?DateTimeImmutable $pausedUntil): void
    {
        $manager = $this->doctrine->getManagerForClass($user::class);
        if (!$manager instanceof EntityManagerInterface) {
            return;
        }
        $metadata = $manager->getClassMetadata($user::class);
        if (!$metadata->hasField(self::FIELD_PAUSED_AT) || !$metadata->hasField(self::FIELD_PAUSED_UNTIL)) {
            return;
        }
        $values = [self::FIELD_PAUSED_AT => $pausedAt, self::FIELD_PAUSED_UNTIL => $pausedUntil];
        foreach ($values as $field => $value) {
            // @igor-ignore - Sets a field on the caller's entity through its metadata; the metadata itself is not changed.
            $metadata->setFieldValue($user, $field, $value);
        }
        if ($manager->contains($user)) {
            $unitOfWork = $manager->getUnitOfWork();
            foreach ($values as $field => $value) {
                // @igor-ignore - The request's own unit of work (the host clears it between requests), so a later flush writes nothing.
                $unitOfWork->setOriginalEntityProperty(spl_object_id($user), $field, $value);
            }
        }
    }

    public function afterCommit(PauseSubject $subject, Closure $effect): void
    {
        [$manager] = $this->target($subject->profile);
        if ($this->commits instanceof CommitQueue && $this->commits->hold($manager->getConnection(), $effect)) {
            return;
        }
        $effect();
    }

    /**
     * One conditional UPDATE of both columns by identifier; true when it changed the row.
     */
    private function update(PauseSubject $subject, ?DateTimeImmutable $pausedAt, ?DateTimeImmutable $pausedUntil, string $condition, DateTimeImmutable $now): bool
    {
        [$manager, $metadata, $idField] = $this->target($subject->profile);
        $query                          = $manager->createQueryBuilder()
            ->update($metadata->getName(), 'u')
            ->set('u.' . self::FIELD_PAUSED_AT, ':pausedAt')
            ->set('u.' . self::FIELD_PAUSED_UNTIL, ':pausedUntil')
            ->where(sprintf('u.%s = :id', $idField))
            ->andWhere($condition)
            ->setParameter('pausedAt', $pausedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('pausedUntil', $pausedUntil, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $subject->userId)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery();
        $execute = static fn (): mixed => $query->execute();
        $changed = $this->runner instanceof UserKitTransactionRunner
            ? $this->runner->statement($manager->getConnection(), $execute)
            : $execute();

        return $changed === 1;
    }

    /**
     * The entity manager, metadata and single identifier field of the profile's user class.
     *
     * @return array{EntityManagerInterface, ClassMetadata<object>, string}
     */
    private function target(string $profile): array
    {
        $class   = $this->profiles->getByName($profile)->userClass;
        $manager = $this->doctrine->getManagerForClass($class);
        if (!$manager instanceof EntityManagerInterface) {
            throw new LogicException(sprintf('NowoUserKitBundle: the user class "%s" is not a Doctrine entity; alias %s to a store of your own.', $class, AccountPauseStoreInterface::class));
        }
        $metadata = $manager->getClassMetadata($class);
        if (!$metadata->hasField(self::FIELD_PAUSED_AT) || !$metadata->hasField(self::FIELD_PAUSED_UNTIL)) {
            throw new LogicException(sprintf('NowoUserKitBundle: the user class "%s" maps no pausedAt / pausedUntil fields; use %s.', $class, PausableAccountTrait::class));
        }

        return [$manager, $metadata, $metadata->getSingleIdentifierFieldName()];
    }

    private function instant(mixed $value): ?DateTimeImmutable
    {
        return $value instanceof DateTimeImmutable ? Utc::wallClock($value) : null;
    }
}
