<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Integration\Pause;

use LogicException;
use Nowo\UserKitBundle\Pause\AccountPauseGuard;
use Nowo\UserKitBundle\Pause\Command\SweepPausesCommand;
use Nowo\UserKitBundle\Pause\Event\AccountPausedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountPauseEndedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountResumedEvent;
use Nowo\UserKitBundle\Pause\Exception\AccountPausedException;
use Nowo\UserKitBundle\Pause\PausedRequestPolicyInterface;
use Nowo\UserKitBundle\Pause\RecentAuthenticationCheckerInterface;
use Nowo\UserKitBundle\PersonalData\PersonalDataEraser;
use Nowo\UserKitBundle\PersonalData\PersonalDataExporter;
use Nowo\UserKitBundle\Session\SessionInvalidatorInterface;
use Nowo\UserKitBundle\Tests\Integration\Fixtures\SpySessionInvalidator;
use Nowo\UserKitBundle\Tests\Integration\Pause\Fixtures\PathPolicy;
use Nowo\UserKitBundle\Tests\Integration\Pause\Fixtures\RecentAuth;
use Nowo\UserKitBundle\Tests\Integration\Sessions\Fixtures\Member;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

/**
 * Account pause options: no session registry (host invalidator), refused configurations (Q-UP-4, Q-UP-7), recent
 * authentication, sign-in blocking, host policy, the sweep command, personal data, pages off.
 */
final class AccountPauseConfigurationTest extends AccountPauseKernelTestCase
{
    public function testWithoutTheRegistryTheHostInvalidatorSignsTheSessionsOut(): void
    {
        $this->bootPause(sessions: ['enabled' => false], services: static function (ContainerConfigurator $c): void {
            $c->services()->set(SpySessionInvalidator::class)->public();
            $c->services()->alias(SessionInvalidatorInterface::class, SpySessionInvalidator::class);
        });
        $alice = $this->member('alice@example.com');
        $this->pauses()->pause($alice, 7);

        $spy = $this->container()->get(SpySessionInvalidator::class);
        self::assertInstanceOf(SpySessionInvalidator::class, $spy);
        self::assertSame([$alice], $spy->invalidated);
    }

    public function testThePauseIsRefusedWithoutRegistryOrInvalidator(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('revokes every session of a paused account');
        $this->bootPause(sessions: ['enabled' => false]);
    }

    public function testARememberMeFirewallNeedsTheEpoch(): void
    {
        // Audit QUA-3: remember-me cookies issued before the pause would sign the account back in.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"main" use remember_me');
        $this->bootPause(sessions: ['remember_me_epoch' => ['enabled' => false]]);
    }

    public function testRecentAuthenticationNeedsTheHostCheck(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('require_recent_auth');
        $this->bootPause(ui: ['require_recent_auth' => true]);
    }

    public function testRecentAuthenticationIsAskedBeforePausing(): void
    {
        $this->bootPause(ui: ['require_recent_auth' => true, 'cancel_path' => '/page'], services: static function (ContainerConfigurator $c): void {
            $c->services()->set(RecentAuth::class)->public();
            $c->services()->alias(RecentAuthenticationCheckerInterface::class, RecentAuth::class);
        });
        $alice   = $this->member('alice@example.com');
        $browser = $this->signIn('alice@example.com');
        $crawler = $browser->request('GET', '/account/pause');
        self::assertCount(1, $crawler->filter('a[href="/page"]'), 'Cancel link');
        $form = $crawler->filter('form[data-nowo-ui-region="form"]')->form(['days' => '7']);

        $browser->submit($form);
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString('Confirm your identity again', $this->body($browser));
        self::assertNull($this->pauses()->status($alice)->pausedUntil);

        $recent = $this->container()->get(RecentAuth::class);
        self::assertInstanceOf(RecentAuth::class, $recent);
        $recent->recent = true;
        $crawler        = $browser->request('GET', '/account/pause');
        $browser->submit($crawler->filter('form[data-nowo-ui-region="form"]')->form(['days' => '7']));
        self::assertSame(303, $browser->getResponse()->getStatusCode());
    }

    public function testStatusByIdReadsTheStore(): void
    {
        $this->bootPause();
        $alice = $this->member('alice@example.com');
        self::assertFalse($this->pauses()->statusById((string) $alice->getId())->isPaused());
        $this->pauses()->pause($alice, 30);
        self::assertSame('2026-12-01', $this->pauses()->statusById((string) $alice->getId(), 'default')->pausedUntil?->format('Y-m-d'));
        self::assertFalse($this->pauses()->statusById('999')->isPaused(), 'unknown account');
        self::assertFalse($this->pauses()->statusById('')->isPaused());
    }

    public function testBlockSignInRefusesTheSignIn(): void
    {
        $this->bootPause(['block_sign_in' => true]);
        $alice = $this->member('alice@example.com');
        $this->pauses()->pause($alice, 7);

        // A wrong password never reveals the pause (audit QUA-4): the generic answer only.
        $guess = $this->browser();
        $guess->request('POST', '/login', ['_username' => 'alice@example.com', '_password' => 'wrong']);
        self::assertRedirectsTo($guess, '/login');
        $guess->followRedirect();
        self::assertStringNotContainsString('account_pause.sign_in_blocked', $this->body($guess));
        self::assertStringContainsString('Invalid credentials.', $this->body($guess));

        $browser = $this->signIn('alice@example.com');
        self::assertRedirectsTo($browser, '/login');
        $browser->followRedirect();
        self::assertStringContainsString('account_pause.sign_in_blocked', $this->body($browser));

        $this->clock()->modify('+7 days');
        $browser = $this->signIn('alice@example.com');
        self::assertRedirectsTo($browser, '/page');
    }

    public function testTheHostPolicyDecidesFirst(): void
    {
        $this->bootPause(services: static function (ContainerConfigurator $c): void {
            $c->services()->set(PathPolicy::class)->public();
            $c->services()->alias(PausedRequestPolicyInterface::class, PathPolicy::class);
        });
        $alice = $this->member('alice@example.com');
        $this->pauses()->pause($alice, 7);
        $browser = $this->signIn('alice@example.com');

        $browser->request('GET', '/page/policy-allowed');
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        $browser->request('GET', '/page/export');
        self::assertSame(303, $browser->getResponse()->getStatusCode(), 'the policy refuses an attribute-allowed page');

        $policy = $this->container()->get(PathPolicy::class);
        self::assertInstanceOf(PathPolicy::class, $policy);
        self::assertSame('page_export', $policy->asked[1]->routeName);
        self::assertSame('main', $policy->asked[1]->firewall);
        self::assertSame('GET', $policy->asked[1]->method);
        self::assertSame('default', $policy->asked[1]->profile);
    }

    public function testTheSweepClearsEndedPausesOnce(): void
    {
        $this->bootPause(userKit: []);
        $alice = $this->member('alice@example.com');
        $bob   = $this->member('bob@example.com');
        $carol = $this->member('carol@example.com');
        $this->pauses()->pause($alice, 7);
        $this->pauses()->pause($bob, 7);
        $this->pauses()->pause($carol, 30);
        $this->clock()->modify('+8 days');

        $tester = $this->command();
        self::assertSame(Command::SUCCESS, $tester->execute(['--batch-size' => '1']));
        self::assertStringContainsString('Cleared 2 ended account pause(s).', $tester->getDisplay());
        self::assertCount(2, $this->log()->of(AccountPauseEndedEvent::class));
        self::assertSame(Command::SUCCESS, $tester->execute(['profile' => 'default']));
        self::assertCount(2, $this->log()->of(AccountPauseEndedEvent::class), 'nothing left to clear');
        self::assertTrue($this->pauses()->status($this->em()->find(Member::class, $carol->getId()) ?? $carol)->isPaused());

        self::assertSame(Command::INVALID, $tester->execute(['profile' => 'admins']));
        self::assertSame(Command::INVALID, $tester->execute(['--batch-size' => '0']));
        self::assertSame(Command::INVALID, $tester->execute(['--max-batches' => '0']));
        self::assertSame(0, $this->pauses()->sweep('default'));
    }

    public function testPersonalDataExportsAndErasesThePause(): void
    {
        $this->bootPause(userKit: ['personal_data' => ['enabled' => true]], services: static function (ContainerConfigurator $c): void {
            $c->services()->alias('test.pause.exporter', PersonalDataExporter::class)->public();
            $c->services()->alias('test.pause.eraser', PersonalDataEraser::class)->public();
        });
        $alice = $this->member('alice@example.com');
        $this->pauses()->pause($alice, 7);

        $exporter = $this->container()->get('test.pause.exporter');
        self::assertInstanceOf(PersonalDataExporter::class, $exporter);
        $section = $exporter->export($alice)['sections']['account_pause'] ?? null;
        self::assertSame(['status' => 'paused', 'pausedAt' => '2026-11-01T10:00:00+00:00', 'pausedUntil' => '2026-11-08T10:00:00+00:00'], $section);

        $eraser = $this->container()->get('test.pause.eraser');
        self::assertInstanceOf(PersonalDataEraser::class, $eraser);
        self::assertContains('account_pause', $eraser->erase($alice, $alice));
        $this->em()->clear();
        $fresh = $this->em()->find(Member::class, $alice->getId());
        self::assertInstanceOf(Member::class, $fresh);
        self::assertNull($fresh->getPausedUntil(), 'an erasure while paused ends the pause');
        // Audit QUA-v-2: the early end is reported like a resume (no actor), not as an end on its own.
        $resumed = $this->log()->of(AccountResumedEvent::class);
        self::assertCount(1, $resumed);
        self::assertNull($resumed[0]->actorId);
        self::assertCount(0, $this->log()->of(AccountPauseEndedEvent::class));
    }

    public function testAnUnclearedEndIsReportedBeforeAnErasureOrANewPause(): void
    {
        $this->bootPause(userKit: ['personal_data' => ['enabled' => true]], services: static function (ContainerConfigurator $c): void {
            $c->services()->alias('test.pause.eraser', PersonalDataEraser::class)->public();
        });
        $alice = $this->member('alice@example.com');
        $this->pauses()->pause($alice, 7);
        $this->clock()->modify('+8 days');

        // Audit QUA-10: a new pause first ends the old one (one AccountPauseEndedEvent), then pauses again.
        $this->pauses()->pause($alice, 7);
        self::assertCount(1, $this->log()->of(AccountPauseEndedEvent::class));
        self::assertCount(2, $this->log()->of(AccountPausedEvent::class));

        $this->clock()->modify('+8 days');
        $eraser = $this->container()->get('test.pause.eraser');
        self::assertInstanceOf(PersonalDataEraser::class, $eraser);
        $eraser->erase($alice, $alice);
        self::assertCount(2, $this->log()->of(AccountPauseEndedEvent::class), 'the erasure reports the uncleared end');
    }

    public function testWithoutThePagesBlockedRequestsGetA403(): void
    {
        $this->bootPause(ui: ['enabled' => false]);
        $alice = $this->member('alice@example.com');
        $this->pauses()->pause($alice, 7);
        $browser = $this->signIn('alice@example.com');

        $browser->request('GET', '/page');
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        self::assertSame('The account is paused.', $this->body($browser));
        $browser->request('GET', '/page/already');
        self::assertSame(409, $browser->getResponse()->getStatusCode());
        $browser->request('GET', '/account/pause');
        self::assertSame(404, $browser->getResponse()->getStatusCode(), 'the pages are not mounted');
    }

    public function testTheRedirectRouteItselfIsNeverRedirectedToItself(): void
    {
        $this->bootPause(['redirect_route' => 'page_plain']);
        $alice = $this->member('alice@example.com');
        $this->pauses()->pause($alice, 7);
        $browser = $this->signIn('alice@example.com');

        $browser->request('GET', '/page');
        self::assertRedirectsTo($browser, '/page/plain');
        $browser->request('GET', '/page/plain');
        self::assertSame(200, $browser->getResponse()->getStatusCode());
    }

    public function testTheGuardOfAnActiveAccountPasses(): void
    {
        $this->bootPause();
        $alice = $this->member('alice@example.com');
        $guard = $this->container()->get(AccountPauseGuard::class);
        self::assertInstanceOf(AccountPauseGuard::class, $guard);
        $guard->assertActive($alice);
        self::assertFalse($guard->isPaused($alice));
        $this->pauses()->pause($alice, 7);
        self::assertTrue($guard->isPaused($alice));
        $this->expectException(AccountPausedException::class);
        $guard->assertActive($alice);
    }

    private function command(): CommandTester
    {
        self::assertNotNull($this->kernel);
        $application = new Application($this->kernel);

        return new CommandTester($application->find(SweepPausesCommand::NAME));
    }
}
