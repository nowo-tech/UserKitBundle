<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Load;

use Nowo\UserKitBundle\Pause\AccountPauseManagerInterface;
use Nowo\UserKitBundle\Pause\Event\AccountPausedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountPauseEndedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountResumedEvent;
use Nowo\UserKitBundle\Pause\Exception\AccountAlreadyPausedException;
use Nowo\UserKitBundle\Tests\Integration\Sessions\Fixtures\Member;
use Nowo\UserKitBundle\Tests\Load\Support\LoadTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

use function sprintf;

/**
 * 1.25.0 (REQ-RUNTIME-003, docs/CONCURRENCY.md), two sessions on MySQL 8.4 / MariaDB 11.4 / PostgreSQL 16: every pause
 * write is one conditional UPDATE of the user's row, so the row lock serialises two writers and the second one
 * re-evaluates its predicate on the committed row: exactly one effect, and an event only for the writer that changed it.
 * The peer session plays another worker that wrote first and commits a moment later.
 */
final class AccountPauseRaceTest extends LoadTestCase
{
    /** @var list<object> */
    private array $events = [];

    public function testASecondPauseThatWaitedForTheFirstIsRefused(): void
    {
        $alice = $this->bootWith();
        $this->peerWrites(sprintf("UPDATE user_kit_test_member SET paused_at = '2026-11-01 10:00:00', paused_until = '2026-11-08 10:00:00' WHERE id = %d AND (paused_until IS NULL OR paused_until <= '2026-11-01 10:00:00')", $alice->getId()));

        try {
            $this->pauses()->pause($alice, 30);
            self::fail('the second pause was applied');
        } catch (AccountAlreadyPausedException $e) {
            self::assertSame('2026-11-08 10:00:00', $e->pausedUntil?->format('Y-m-d H:i:s'), 'the winner\'s pause');
        }
        $this->peerCommitted();
        self::assertSame([], $this->events, 'no event for the loser');
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM user_kit_test_member WHERE paused_until = '2026-11-08 10:00:00'"));
        $this->assertHealthy();
    }

    public function testAResumeRacingAPauseIsOneOfTheTwoOrders(): void
    {
        $alice = $this->bootWith();
        $this->peerWrites(sprintf("UPDATE user_kit_test_member SET paused_at = '2026-11-01 10:00:00', paused_until = '2026-11-08 10:00:00' WHERE id = %d AND paused_until IS NULL", $alice->getId()));

        // MySQL / MariaDB re-read the committed row (the resume runs after the pause); PostgreSQL skips a row whose
        // snapshot did not match (the resume ran first and found nothing). Either way the row and the events agree.
        $resumed = $this->pauses()->resume($alice);
        $this->peerCommitted();
        self::assertCount($resumed ? 1 : 0, $this->events, 'an event only when the resume changed the row');
        if ($resumed) {
            self::assertInstanceOf(AccountResumedEvent::class, $this->events[0]);
        }
        self::assertSame($resumed ? 0 : 1, $this->rows('SELECT COUNT(*) FROM user_kit_test_member WHERE paused_until IS NOT NULL'));
        $this->assertHealthy();
    }

    public function testTheLazyEndThatLostToTheSweepDispatchesNothing(): void
    {
        $alice = $this->bootWith();
        $this->connection()->executeStatement(sprintf("UPDATE user_kit_test_member SET paused_at = '2026-10-18 10:00:00', paused_until = '2026-10-25 10:00:00' WHERE id = %d", $alice->getId()));
        $this->em()->clear();
        $stale = $this->em()->find(Member::class, $alice->getId());
        self::assertInstanceOf(Member::class, $stale);
        self::assertTrue($this->pauses()->status($stale)->isEnded());
        $this->peerWrites(sprintf("UPDATE user_kit_test_member SET paused_at = NULL, paused_until = NULL WHERE id = %d AND paused_until <= '2026-11-01 10:00:00'", $alice->getId()));

        self::assertFalse($this->pauses()->endIfExpired($stale), 'the other writer cleared it first');
        $this->peerCommitted();
        self::assertSame([], $this->events, 'one AccountPauseEndedEvent per pause: the winner\'s');
        $this->assertHealthy();
    }

    private function bootWith(): Member
    {
        $this->boot(['sessions' => ['enabled' => true, 'remember_me_epoch' => ['enabled' => true]], 'account_pause' => ['enabled' => true]]);
        $dispatcher = $this->container()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        foreach ([AccountPausedEvent::class, AccountResumedEvent::class, AccountPauseEndedEvent::class] as $event) {
            $dispatcher->addListener($event, function (object $e): void {
                $this->events[] = $e;
            });
        }

        return $this->member('alice@example.com');
    }

    /**
     * The peer writes the row in an open transaction and commits after a second, while this session's write waits.
     */
    private function peerWrites(string $sql): void
    {
        $peer = $this->otherSession();
        self::assertSame('OK', $peer->execute('BEGIN'));
        self::assertSame('OK', $peer->execute($sql));
        $peer->send($this->sleepStatement(1.0));
        $peer->send('COMMIT');
    }

    private function peerCommitted(): void
    {
        self::assertSame('OK', $this->otherSession()->await());
        self::assertSame('OK', $this->otherSession()->await());
    }

    private function pauses(): AccountPauseManagerInterface
    {
        return $this->get(AccountPauseManagerInterface::class);
    }
}
