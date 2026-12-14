<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Unit\Pause;

use DateTimeImmutable;
use Nowo\UserKitBundle\Pause\AccountPauseGuard;
use Nowo\UserKitBundle\Pause\AccountPauseManager;
use Nowo\UserKitBundle\Pause\Event\AccountPausedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountPauseEndedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountResumedEvent;
use Nowo\UserKitBundle\Pause\Exception\AccountAlreadyPausedException;
use Nowo\UserKitBundle\Pause\Exception\AccountPausedException;
use Nowo\UserKitBundle\Pause\Exception\AccountPauseUnavailableException;
use Nowo\UserKitBundle\Pause\PersonalData\AccountPauseEraser;
use Nowo\UserKitBundle\Pause\PersonalData\AccountPauseExportProvider;
use Nowo\UserKitBundle\Pause\Security\AccountPauseVoter;
use Nowo\UserKitBundle\PersonalData\ErasureRequest;
use Nowo\UserKitBundle\Profile\ProfileRegistry;
use Nowo\UserKitBundle\Session\SessionInvalidatorInterface;
use Nowo\UserKitBundle\Sessions\Model\RevocationReason;
use Nowo\UserKitBundle\Sessions\UserSessionsInterface;
use Nowo\UserKitBundle\Tests\Support\ProfileRegistryFactory;
use Nowo\UserKitBundle\Tests\Unit\Pause\Fixtures\InMemoryPauseStore;
use Nowo\UserKitBundle\Tests\Unit\Pause\Fixtures\PausableUser;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The manager on a host store (DDD shape): conditional writes, events only for the winner, effects after commit,
 * self-service only, the lazy end and the sweep; the guard, the voter and the personal data units.
 */
final class AccountPauseManagerTest extends TestCase
{
    private MockClock $clock;

    private InMemoryPauseStore $store;

    /** @var list<object> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->clock  = new MockClock('2026-11-01 10:00:00');
        $this->store  = new InMemoryPauseStore();
        $this->events = [];
    }

    public function testPauseRevokesThroughTheRegistryAfterCommit(): void
    {
        $sessions = $this->createMock(UserSessionsInterface::class);
        $user     = new PausableUser('7');
        $sessions->expects(self::once())->method('revokeAll')->with($user, $user, RevocationReason::AccountChanged, null, AccountPauseManager::REVOCATION_REASON)->willReturn(2);
        $invalidator = $this->createMock(SessionInvalidatorInterface::class);
        $invalidator->expects(self::never())->method('invalidateSessionsForUser');
        $this->store->hold = true;

        $status = $this->manager($sessions, $invalidator)->pause($user, 7, $user);
        self::assertTrue($status->isPaused());
        self::assertSame('2026-11-08 10:00:00', $user->pausedUntil?->format('Y-m-d H:i:s'));
        self::assertSame([], $this->events, 'nothing before the commit');
        foreach ($this->store->held as $effect) {
            $effect();
        }
        self::assertCount(1, $this->events);
        $event = $this->events[0];
        self::assertInstanceOf(AccountPausedEvent::class, $event);
        self::assertSame(['7', 'default', 7, '7'], [$event->userId, $event->profile, $event->days, $event->actorId]);
    }

    public function testWithoutTheRegistryTheInvalidatorRuns(): void
    {
        $user        = new PausableUser('7');
        $invalidator = $this->createMock(SessionInvalidatorInterface::class);
        $invalidator->expects(self::once())->method('invalidateSessionsForUser')->with($user);
        $this->manager(null, $invalidator)->pause($user, 30);
        self::assertInstanceOf(AccountPausedEvent::class, $this->events[0]);
        self::assertNull($this->events[0]->actorId);
    }

    public function testUnavailableAccounts(): void
    {
        $manager = $this->manager();
        foreach ([[new stdClass(), null], [new PausableUser(null), null], [new PausableUser('1'), new PausableUser('2')], [new PausableUser('1'), new stdClass()]] as [$user, $actor]) {
            try {
                $manager->pause($user, 7, $actor);
                self::fail('pause accepted');
            } catch (AccountPauseUnavailableException) {
            }
        }
        $this->expectException(AccountPauseUnavailableException::class);
        $this->manager(registry: ProfileRegistryFactory::single(PausableUser::class))->resume(new PausableUser('1'));
    }

    public function testStatusOfUsersOutsideThePause(): void
    {
        self::assertFalse($this->manager()->status(new stdClass())->isPaused());
        $off  = $this->manager(registry: ProfileRegistryFactory::single(PausableUser::class, ['account_pause' => $this->config(false)]));
        $user = new PausableUser('1', new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-12-01'));
        self::assertFalse($off->status($user)->isPaused());
        self::assertFalse($off->statusById('1')->isPaused());
        self::assertFalse($off->endIfExpired($user));
        self::assertSame(0, $off->sweep('default'));
    }

    public function testResumeAndTheLazyEnd(): void
    {
        $manager = $this->manager();
        $user    = new PausableUser('1');
        self::assertFalse($manager->resume($user), 'not paused');
        $manager->pause($user, 7);
        $this->clock->modify('+1 day');
        self::assertTrue($manager->resume($user, $user));
        self::assertNull($user->pausedUntil);
        $resumed = $this->events[1];
        self::assertInstanceOf(AccountResumedEvent::class, $resumed);
        self::assertSame('2026-11-02 10:00:00', $resumed->resumedAt->format('Y-m-d H:i:s'));

        $manager->pause($user, 7);
        self::assertFalse($manager->endIfExpired($user), 'still running');
        $this->clock->modify('+7 days');
        self::assertTrue($manager->endIfExpired($user));
        self::assertFalse($manager->endIfExpired($user), 'once');
        $ended = $this->events[3];
        self::assertInstanceOf(AccountPauseEndedEvent::class, $ended);
        self::assertSame('2026-11-09 10:00:00', $ended->endedAt->format('Y-m-d H:i:s'));

        self::assertFalse($manager->endIfExpired(new stdClass()));
        self::assertFalse($manager->endIfExpired(new PausableUser(null, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-02'))));
    }

    public function testAnotherRequestClearedTheEndedPauseFirst(): void
    {
        $manager = $this->manager();
        $user    = new PausableUser('1');
        $manager->pause($user, 7);
        $this->clock->modify('+8 days');
        $stale = new PausableUser('1', $user->pausedAt, $user->pausedUntil);
        self::assertSame(1, $manager->sweep('default', 0));
        self::assertFalse($manager->endIfExpired($stale), 'the sweep won');
        self::assertCount(2, $this->events);
    }

    public function testAnInconsistentRowIsLoggedNotThrown(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('warning')->with(self::stringContains('ends before it starts'));
        $manager = $this->manager(logger: $logger);
        $user    = new PausableUser('1', new DateTimeImmutable('2026-11-09 10:00:00'), new DateTimeImmutable('2026-11-05 10:00:00'));
        self::assertTrue($manager->status($user)->isPaused());
        $this->store->rows['default/1'] = [$user->pausedAt, $user->pausedUntil];
        self::assertTrue($manager->statusById('1')->isPaused());
    }

    public function testAFailedRevocationIsLoggedAndRetriedByARepeat(): void
    {
        $user     = new PausableUser('1');
        $sessions = $this->createMock(UserSessionsInterface::class);
        $sessions->expects(self::exactly(2))->method('revokeAll')->willReturnOnConsecutiveCalls(self::throwException(new RuntimeException('down')), 3);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('could not be revoked'), ['exception_class' => RuntimeException::class]);
        $manager = $this->manager($sessions, logger: $logger);

        // Audit QUA-8: the pause is committed; the failure does not reach the caller, who signs its browser out.
        self::assertTrue($manager->pause($user, 7, $user)->isPaused());
        self::assertInstanceOf(AccountPausedEvent::class, $this->events[0]);
        try {
            $manager->pause($user, 7, $user);
            self::fail('a second pause');
        } catch (AccountAlreadyPausedException $e) {
            self::assertSame('2026-11-08 10:00:00', $e->pausedUntil?->format('Y-m-d H:i:s'));
        }
        self::assertCount(1, $this->events, 'no second AccountPausedEvent');
    }

    public function testTheGuardShowsTheEndOnlyToTheSignedInAccount(): void
    {
        $manager = $this->manager();
        $owner   = new PausableUser('1');
        $manager->pause($owner, 7);
        $tokens = new TokenStorage();
        $guard  = new AccountPauseGuard($manager, $tokens, $this->store);
        foreach ([null, new PausableUser('2'), $owner, new PausableUser('1')] as $i => $current) {
            $tokens->setToken($current instanceof \Nowo\UserKitBundle\Tests\Unit\Pause\Fixtures\PausableUser ? new UsernamePasswordToken($current, 'main') : null);
            try {
                $guard->assertActive($owner);
                self::fail('paused');
            } catch (AccountPausedException $e) {
                self::assertSame($i >= 2, $e->pausedUntil instanceof DateTimeImmutable, (string) $i);
            }
        }
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('x', null), 'main'));
        try {
            (new AccountPauseGuard($manager, $tokens))->assertActive($owner);
            self::fail('paused');
        } catch (AccountPausedException $e) {
            self::assertNull($e->pausedUntil);
        }

        $voter = new AccountPauseVoter($manager);
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote(new UsernamePasswordToken($owner, 'main'), new stdClass(), [AccountPauseVoter::ACCOUNT_ACTIVE]), 'not an account');
    }

    public function testGuardVoterAndPersonalData(): void
    {
        $manager = $this->manager();
        $user    = new PausableUser('1');
        $voter   = new AccountPauseVoter($manager);
        $token   = new UsernamePasswordToken($user, 'main', ['ROLE_USER']);
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, null, [AccountPauseVoter::ACCOUNT_ACTIVE]));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, null, ['ROLE_USER']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, 'scalar', [AccountPauseVoter::ACCOUNT_ACTIVE]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote(new NullToken(), null, [AccountPauseVoter::ACCOUNT_ACTIVE]));

        $export = new AccountPauseExportProvider($manager);
        self::assertSame('account_pause', $export->getSectionKey());
        self::assertFalse($export->supports(new stdClass()));
        self::assertSame(['status' => 'active', 'pausedAt' => null, 'pausedUntil' => null], $export->export($user));

        $manager->pause($user, 7);
        $vote = new Vote();
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $user, [AccountPauseVoter::ACCOUNT_ACTIVE], $vote));
        self::assertSame(['The account is paused.'], $vote->reasons);
        self::assertTrue((new AccountPauseGuard($manager))->isPaused($user));

        $eraser = new AccountPauseEraser();
        self::assertSame('account_pause', $eraser->getKey());
        self::assertFalse($eraser->supports($user), 'only users exposing clearAccountPause()');
        $eraser->erase(new ErasureRequest($user));
        self::assertNotNull($user->pausedUntil);
    }

    private function manager(?UserSessionsInterface $sessions = null, ?SessionInvalidatorInterface $invalidator = null, ?ProfileRegistry $registry = null, ?LoggerInterface $logger = null): AccountPauseManager
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            $this->events[] = $event;

            return $event;
        });

        return new AccountPauseManager(
            $registry ?? ProfileRegistryFactory::single(PausableUser::class, ['account_pause' => $this->config(true)]),
            $this->store,
            $this->clock,
            $invalidator ?? $this->createMock(SessionInvalidatorInterface::class),
            $sessions,
            $dispatcher,
            $logger,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function config(bool $enabled): array
    {
        return ['enabled' => $enabled, 'durations' => [7, 30, 90], 'allowed_routes' => [], 'redirect_route' => 'r', 'api_path_prefixes' => ['/api/'], 'block_sign_in' => false, 'lazy_end' => true];
    }
}
