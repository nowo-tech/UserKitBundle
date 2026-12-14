<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Unit\Pause;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Nowo\UserKitBundle\Pause\AccountPauseSettings;
use Nowo\UserKitBundle\Pause\AccountPauseState;
use Nowo\UserKitBundle\Pause\AccountPauseStatus;
use Nowo\UserKitBundle\Pause\Exception\AccountAlreadyPausedException;
use Nowo\UserKitBundle\Pause\Exception\AccountPausedException;
use Nowo\UserKitBundle\Pause\Exception\InvalidPauseDurationException;
use Nowo\UserKitBundle\Pause\PauseDuration;
use Nowo\UserKitBundle\Pause\PauseRecord;
use Nowo\UserKitBundle\Pause\PauseSubject;
use Nowo\UserKitBundle\Pause\Utc;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

use const DATE_ATOM;

/**
 * Status computed on read (Q-UP-2), durations from the configured set, the UTC convention.
 */
final class AccountPauseValueObjectsTest extends TestCase
{
    public function testStatusAtTheEdgesOfThePause(): void
    {
        $at    = new DateTimeImmutable('2026-11-01 10:00:00', new DateTimeZone('UTC'));
        $until = new DateTimeImmutable('2026-11-08 10:00:00', new DateTimeZone('UTC'));

        $before = AccountPauseStatus::at($at, $until, $until->modify('-1 second'));
        self::assertTrue($before->isPaused());
        self::assertFalse($before->isEnded());
        self::assertNull($before->endedAt());

        $exact = AccountPauseStatus::at($at, $until, $until);
        self::assertSame(AccountPauseState::Ended, $exact->state);
        self::assertTrue($exact->isEnded());
        self::assertFalse($exact->isPaused());
        self::assertSame($until, $exact->endedAt());

        $none = AccountPauseStatus::at(null, null, $until);
        self::assertSame(AccountPauseState::Active, $none->state);
        self::assertNull($none->pausedUntil);
        self::assertTrue(AccountPauseStatus::at($at, $until, $at)->isPaused());
        self::assertTrue((new PauseRecord($at, $until))->statusAt($at)->isPaused());

        // A clock a little behind the server that paused still reads "paused".
        self::assertTrue(AccountPauseStatus::at($at, $until, $at->modify('-5 seconds'))->isPaused());
    }

    public function testAPauseThatEndsBeforeItStartsIsReadUntilItsEnd(): void
    {
        // Audit QUA-6: an inconsistent row never throws (no 500 on every request); it is flagged for a warning.
        $status = AccountPauseStatus::at(new DateTimeImmutable('2026-11-08'), new DateTimeImmutable('2026-11-03'), new DateTimeImmutable('2026-11-02'));
        self::assertTrue($status->isPaused());
        self::assertTrue($status->isInconsistent());
        self::assertTrue(AccountPauseStatus::at(new DateTimeImmutable('2026-11-08'), new DateTimeImmutable('2026-11-03'), new DateTimeImmutable('2026-11-04'))->isEnded());
        self::assertFalse(AccountPauseStatus::at(new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-11-03'), new DateTimeImmutable('2026-11-02'))->isInconsistent());
        self::assertFalse(AccountPauseStatus::active()->isInconsistent());
    }

    public function testDurationsComeFromTheConfiguredSet(): void
    {
        $duration = PauseDuration::of(30, [7, 30, 90]);
        self::assertSame(30, $duration->days);
        $start = new DateTimeImmutable('2026-03-25 10:00:00', new DateTimeZone('Europe/Madrid'));
        self::assertSame(30 * 86400, $duration->endsAt($start)->getTimestamp() - $start->getTimestamp(), 'exactly 30 × 24 h, across a DST change');

        foreach ([[5, [7]], [0, [0]], [3651, [3651]]] as [$days, $allowed]) {
            try {
                PauseDuration::of($days, $allowed);
                self::fail($days . ' days accepted');
            } catch (InvalidPauseDurationException $e) {
                self::assertSame($days, $e->days);
                self::assertSame($allowed, $e->allowed);
            }
        }
    }

    public function testUtcTruncatesAndReadsTheWallClockAsUtc(): void
    {
        $clock = new MockClock(new DateTimeImmutable('2026-11-01 11:00:00.654321', new DateTimeZone('Europe/Madrid')));
        self::assertSame('2026-11-01T10:00:00.000000+00:00', Utc::now($clock)->format('Y-m-d\TH:i:s.uP'));
        self::assertNull(Utc::wallClock(null));
        self::assertSame('2026-11-01T10:00:00+00:00', Utc::wallClock(new DateTimeImmutable('2026-11-01 10:00:00', new DateTimeZone('America/New_York')))?->format(DATE_ATOM));
    }

    public function testSubjectsNeedAProfileAndAnId(): void
    {
        self::assertSame('7', (new PauseSubject('default', '7'))->userId);
        $this->expectException(InvalidArgumentException::class);
        new PauseSubject('default', '');
    }

    public function testSettingsAndExceptions(): void
    {
        $settings = AccountPauseSettings::fromConfig([
            'enabled'           => true,
            'durations'         => [7, 30],
            'allowed_routes'    => ['a'],
            'redirect_route'    => 'r',
            'api_path_prefixes' => ['/api/'],
            'block_sign_in'     => true,
            'lazy_end'          => false,
        ]);
        self::assertSame([7, 30], $settings->durations);
        self::assertTrue($settings->blockSignIn);
        self::assertFalse($settings->lazyEnd);
        self::assertFalse((new AccountPauseSettings())->enabled);

        self::assertSame('The account is paused.', (new AccountPausedException())->getMessage());
        self::assertNull((new AccountAlreadyPausedException())->pausedUntil);
    }
}
