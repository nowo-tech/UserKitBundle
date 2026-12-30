<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Integration\Pause;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Nowo\UserKitBundle\Pause\AccountPauseStoreInterface;
use Nowo\UserKitBundle\Pause\Doctrine\DoctrineAccountPauseStore;
use Nowo\UserKitBundle\Pause\Event\AccountPausedEvent;
use Nowo\UserKitBundle\Pause\PauseSubject;
use Nowo\UserKitBundle\Tests\Integration\Sessions\Fixtures\Member;
use Nowo\UserKitBundle\Tests\Support\ProfileRegistryFactory;
use stdClass;
use Stringable;

use const DATE_ATOM;

/**
 * The Doctrine store on SQLite: conditional writes, identifiers, the loaded entity mirrored without a flush, effects
 * held until the application's transaction commits (dropped on rollback).
 */
final class DoctrineAccountPauseStoreTest extends AccountPauseKernelTestCase
{
    public function testConditionalWritesAndIdentifiers(): void
    {
        $this->bootPause();
        $alice   = $this->member('alice@example.com');
        $store   = $this->pauseStore();
        $subject = new PauseSubject('default', (string) $alice->getId());
        $now     = new DateTimeImmutable('2026-11-01 10:00:00', new DateTimeZone('UTC'));
        $until   = $now->modify('+7 days');

        self::assertSame((string) $alice->getId(), $store->idOf($alice));
        self::assertNull($store->idOf(new stdClass()));
        self::assertNull($store->idOf(new Member('new@example.com', 'x')), 'not persisted yet');

        self::assertTrue($store->markPaused($subject, $now, $until, $now));
        self::assertFalse($store->markPaused($subject, $now, $until, $now), 'already paused');
        self::assertFalse($store->clearExpired($subject, $now), 'not ended');
        self::assertSame([], $store->findExpired('default', $now, 10));
        self::assertSame($until->format(DATE_ATOM), $store->read($subject)?->pausedUntil?->format(DATE_ATOM));
        self::assertNull($store->read(new PauseSubject('default', '404')));
        self::assertFalse($store->markPaused(new PauseSubject('default', '404'), $now, $until, $now));

        $later   = $until->modify('+1 second');
        $expired = $store->findExpired('default', $later, 10);
        self::assertCount(1, $expired);
        self::assertSame((string) $alice->getId(), $expired[0]->subject->userId);
        self::assertTrue($store->markPaused($subject, $later, $later->modify('+7 days'), $later), 'a new pause after the end');
        self::assertTrue($store->markResumed($subject, $later));
        self::assertFalse($store->markResumed($subject, $later));

        // The pause was never flushed: the loaded entity mirrors the write and a later flush writes nothing.
        $store->apply($alice, $now, $until);
        self::assertSame($until->format(DATE_ATOM), $alice->getPausedUntil()?->format(DATE_ATOM));
        $this->em()->flush();
        self::assertNull($store->read($subject)?->pausedUntil, 'the flush did not write the mirrored values');
        $store->apply(new stdClass(), null, null);
        $detached = new Member('detached@example.com', 'x');
        $store->apply($detached, $now, $until);
        self::assertSame($until->format(DATE_ATOM), $detached->getPausedUntil()?->format(DATE_ATOM));
    }

    public function testEffectsWaitForTheApplicationsCommit(): void
    {
        $this->bootPause();
        $alice      = $this->member('alice@example.com');
        $connection = $this->em()->getConnection();

        $connection->beginTransaction();
        $this->pauses()->pause($alice, 7);
        self::assertCount(0, $this->log()->of(AccountPausedEvent::class), 'held');
        $connection->commit();
        $this->em()->flush();
        self::assertCount(1, $this->log()->of(AccountPausedEvent::class), 'after the commit');

        $this->clock()->modify('+8 days');
        $connection->beginTransaction();
        $this->pauses()->pause($alice, 7);
        $connection->rollBack();
        // The flush is only the CommitQueue's release boundary here; the transaction above is already rolled back.
        // @phpstan-ignore frankenphp.worker.noFlushInHandWrittenTransaction (the transaction above is already rolled back)
        $this->em()->flush();
        self::assertCount(1, $this->log()->of(AccountPausedEvent::class), 'dropped on rollback');
    }

    public function testOtherIdentifierShapesAndMisconfiguredClasses(): void
    {
        $registry = $this->createMock(ManagerRegistry::class);
        $manager  = $this->createMock(EntityManagerInterface::class);
        $metadata = $this->createMock(ClassMetadata::class);
        $registry->method('getManagerForClass')->willReturnCallback(static fn (string $class): ?EntityManagerInterface => $class === stdClass::class ? $manager : null);
        $manager->method('getClassMetadata')->willReturn($metadata);
        $metadata->method('hasField')->willReturn(false);
        $metadata->method('getIdentifierValues')->willReturnOnConsecutiveCalls(
            ['id' => new class implements Stringable {
                public function __toString(): string
                {
                    return 'uuid-1';
                }
            }],
            ['id' => ''],
            ['a' => 1, 'b' => 2],
        );
        $store = new DoctrineAccountPauseStore($registry, ProfileRegistryFactory::fromProfiles([
            'objects' => ['user_class' => stdClass::class, 'account_status' => ['enabled' => true, 'field' => 'enabled', 'invalidate_sessions_on_disable' => false], 'last_activity' => ['enabled' => false, 'field' => 'x', 'online_threshold' => 1, 'update_throttle' => 0]],
            'members' => ['user_class' => Member::class, 'account_status' => ['enabled' => true, 'field' => 'enabled', 'invalidate_sessions_on_disable' => false], 'last_activity' => ['enabled' => false, 'field' => 'x', 'online_threshold' => 1, 'update_throttle' => 0]],
        ], 'objects'));
        self::assertSame('uuid-1', $store->idOf(new stdClass()));
        self::assertNull($store->idOf(new stdClass()), 'empty id');
        self::assertNull($store->idOf(new stdClass()), 'composite id');
        $store->apply(new stdClass(), null, null);

        try {
            $store->read(new PauseSubject('objects', '1'));
            self::fail('a class without the pause fields');
        } catch (LogicException $e) {
            self::assertStringContainsString('PausableAccountTrait', $e->getMessage());
        }
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is not a Doctrine entity');
        $store->read(new PauseSubject('members', '1'));
    }

    public function testWithoutTheRunnerTheStatementRunsOnce(): void
    {
        $this->bootPause();
        $alice    = $this->member('alice@example.com');
        $doctrine = $this->container()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);
        $store = new DoctrineAccountPauseStore($doctrine, ProfileRegistryFactory::single(Member::class));
        $now   = new DateTimeImmutable('2026-11-01 10:00:00', new DateTimeZone('UTC'));
        self::assertTrue($store->markPaused(new PauseSubject('default', (string) $alice->getId()), $now, $now->modify('+1 day'), $now));
        $ran = false;
        $store->afterCommit(new PauseSubject('default', '1'), static function () use (&$ran): void {
            $ran = true;
        });
        self::assertTrue($ran);
    }

    private function pauseStore(): AccountPauseStoreInterface
    {
        $store = $this->container()->get(AccountPauseStoreInterface::class);
        self::assertInstanceOf(AccountPauseStoreInterface::class, $store);

        return $store;
    }
}
