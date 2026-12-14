<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Integration\Pause;

use Nowo\UserKitBundle\Pause\Event\AccountPausedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountPauseEndedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountResumedEvent;
use Nowo\UserKitBundle\Pause\Event\PausedRequestBlockedEvent;
use Nowo\UserKitBundle\Pause\Exception\AccountAlreadyPausedException;
use Nowo\UserKitBundle\Pause\Exception\AccountPauseUnavailableException;
use Nowo\UserKitBundle\Pause\Exception\InvalidPauseDurationException;
use Nowo\UserKitBundle\Pause\PauseDuration;
use Nowo\UserKitBundle\Tests\Integration\Sessions\Fixtures\Member;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

use function json_decode;

use const DATE_ATOM;
use const JSON_THROW_ON_ERROR;

/**
 * Account pause, end to end (P-01 shape): two accounts; one pauses (every session revoked, sign-in still possible, only
 * the resume page and the allowed routes answer), the other keeps its access; resume restores access; the pause ends
 * at its exact instant and the ended event is dispatched once.
 */
final class AccountPauseFlowTest extends AccountPauseKernelTestCase
{
    public function testPauseRevokesEverySessionAndLeavesOtherAccountsAlone(): void
    {
        $this->bootPause();
        $alice = $this->member('alice@example.com');
        $this->member('bob@example.com');
        $laptop = $this->signIn('alice@example.com');
        $phone  = $this->signIn('alice@example.com');
        $bob    = $this->signIn('bob@example.com');

        $crawler = $laptop->request('GET', '/account/pause');
        self::assertSame(200, $laptop->getResponse()->getStatusCode(), $this->body($laptop));
        self::assertStringContainsString('no-store', (string) $laptop->getResponse()->headers->get('Cache-Control'));
        self::assertCount(3, $crawler->filter('input[type="radio"][name="days"]'));
        self::assertStringContainsString('30 days', $this->body($laptop));
        $buttons = $crawler->filter('[data-nowo-ui-region="form"] button[type="submit"], [data-nowo-ui-region="form"] a');
        self::assertSame('Pause my account', trim($buttons->first()->text()), 'primary action first');

        $form = $crawler->filter('form[data-nowo-ui-region="form"]')->form(['days' => '30']);
        $laptop->submit($form);
        self::assertSame(303, $laptop->getResponse()->getStatusCode(), $this->body($laptop));
        self::assertRedirectsTo($laptop, '/account/pause/resume');

        $paused = $this->log()->of(AccountPausedEvent::class);
        self::assertCount(1, $paused);
        self::assertSame((string) $alice->getId(), $paused[0]->userId);
        self::assertSame((string) $alice->getId(), $paused[0]->actorId);
        self::assertSame('default', $paused[0]->profile);
        self::assertSame(30, $paused[0]->days);
        self::assertSame('2026-12-01T10:00:00+00:00', $paused[0]->pausedUntil->format(DATE_ATOM));
        self::assertSame([], $this->rowsOf($alice), 'every session of the account is revoked');
        self::assertSame(['account_paused'], array_values(array_unique($this->connectionValues('SELECT revoked_reason FROM user_kit_session WHERE revoked_at IS NOT NULL'))));

        // This browser was signed out at once, the other on its next request.
        $laptop->followRedirect();
        self::assertRedirectsTo($laptop, '/login');
        $phone->request('GET', '/page');
        self::assertRedirectsTo($phone, '/login');

        // The owner can sign in, but only reaches the resume page and the allowed routes.
        $again = $this->signIn('alice@example.com');
        $again->request('GET', '/page');
        self::assertSame(303, $again->getResponse()->getStatusCode());
        self::assertRedirectsTo($again, '/account/pause/resume');
        $again->request('GET', '/page/delete');
        self::assertSame(200, $again->getResponse()->getStatusCode());
        $crawler = $again->request('GET', '/account/pause/resume');
        self::assertSame(200, $again->getResponse()->getStatusCode());
        self::assertStringContainsString('Your account is paused until 2026-12-01 10:00 UTC.', $this->body($again));
        $again->request('GET', '/account/pause');
        self::assertRedirectsTo($again, '/account/pause/resume');
        self::assertCount(1, $this->log()->of(PausedRequestBlockedEvent::class));

        // The other account keeps its access.
        $bob->request('GET', '/page');
        self::assertSame(200, $bob->getResponse()->getStatusCode());
        self::assertStringStartsWith('bob@example.com', $this->body($bob));

        // Resume early: the current session goes on.
        $again->submit($crawler->filter('form[data-nowo-ui-region="form"]')->form());
        self::assertSame(303, $again->getResponse()->getStatusCode());
        self::assertRedirectsTo($again, '/');
        $again->request('GET', '/page');
        self::assertSame(200, $again->getResponse()->getStatusCode());
        self::assertStringContainsString('Welcome back', $this->body($again));
        self::assertCount(1, $this->log()->of(AccountResumedEvent::class));
        self::assertNull($this->fresh($alice)->getPausedUntil());

        // Not paused: the resume page goes back, the pause page answers again.
        $again->request('GET', '/account/pause/resume');
        self::assertRedirectsTo($again, '/');
        $again->request('GET', '/account/pause');
        self::assertSame(200, $again->getResponse()->getStatusCode());
    }

    public function testApiCallsOfAPausedAccountGetAProblemDocument(): void
    {
        $this->bootPause();
        $alice = $this->member('alice@example.com');
        $this->pauses()->pause($alice, 7);

        $api = $this->browser();
        $api->request('GET', '/api/page', server: ['PHP_AUTH_USER' => 'alice@example.com', 'PHP_AUTH_PW' => 'secret']);
        self::assertSame(403, $api->getResponse()->getStatusCode(), $this->body($api));
        self::assertSame('application/problem+json', $api->getResponse()->headers->get('Content-Type'));
        self::assertSame('PAUSE_001', $api->getResponse()->headers->get('X-Pause-Code'));
        $problem = json_decode($this->body($api), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['type' => 'urn:nowo:user-kit:problem:account-paused', 'title' => 'Account paused', 'status' => 403, 'code' => 'PAUSE_001', 'pausedUntil' => '2026-11-08T10:00:00+00:00'], $problem);

        $web = $this->signIn('alice@example.com');
        $web->request('GET', '/page', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(403, $web->getResponse()->getStatusCode());
        $web->request('POST', '/page', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertSame(403, $web->getResponse()->getStatusCode());
    }

    public function testThePauseEndsAtItsExactInstantAndTheEndedEventIsDispatchedOnce(): void
    {
        $this->bootPause();
        $alice = $this->member('alice@example.com');
        $this->pauses()->pause($alice, 7);
        $browser = $this->signIn('alice@example.com');

        $this->clock()->modify('+7 days -1 second');
        $browser->request('GET', '/page');
        self::assertSame(303, $browser->getResponse()->getStatusCode(), 'one second before the end: still paused');

        $this->clock()->modify('+1 second');
        $browser->request('GET', '/page');
        self::assertSame(200, $browser->getResponse()->getStatusCode(), 'at the exact end: active');
        $browser->request('GET', '/page');
        self::assertSame(200, $browser->getResponse()->getStatusCode());

        $ended = $this->log()->of(AccountPauseEndedEvent::class);
        self::assertCount(1, $ended, 'dispatched once');
        self::assertSame('2026-11-08T10:00:00+00:00', $ended[0]->endedAt->format(DATE_ATOM));
        self::assertSame([null, null], $this->connectionValues('SELECT paused_until FROM user_kit_test_member UNION ALL SELECT paused_at FROM user_kit_test_member'));
        self::assertCount(0, $this->log()->of(AccountResumedEvent::class));
    }

    public function testWithoutLazyEndTheColumnsStayAndTheAccountIsActive(): void
    {
        $this->bootPause(['lazy_end' => false]);
        $alice = $this->member('alice@example.com');
        $this->pauses()->pause($alice, 7);
        $browser = $this->signIn('alice@example.com');
        $this->clock()->modify('+8 days');

        $browser->request('GET', '/page');
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        self::assertSame([], $this->log()->of(AccountPauseEndedEvent::class));
        self::assertNotNull($this->fresh($alice)->getPausedUntil());
        self::assertTrue($this->pauses()->status($this->fresh($alice))->isEnded());

        // A resume after the natural end clears the columns like a request would, and reports "not paused".
        self::assertFalse($this->pauses()->resume($this->fresh($alice)));
        self::assertCount(1, $this->log()->of(AccountPauseEndedEvent::class));
        self::assertNull($this->fresh($alice)->getPausedUntil());
    }

    public function testAllowedRoutesAttributesAndHostPolicy(): void
    {
        $this->bootPause();
        $alice = $this->member('alice@example.com');
        $this->pauses()->pause($alice, 30);
        $browser = $this->signIn('alice@example.com');

        foreach (['/page/delete' => 'alice', '/page/export' => 'export', '/page/array' => 'export', '/page/invokable' => 'invokable'] as $path => $body) {
            $browser->request('GET', $path);
            self::assertSame(200, $browser->getResponse()->getStatusCode(), $path . ': ' . $this->body($browser));
            self::assertStringStartsWith($body, $this->body($browser));
        }
        foreach (['/page/plain', '/page/policy-allowed', '/page/missing', '/account/sessions'] as $path) {
            $browser->request('GET', $path);
            self::assertSame(303, $browser->getResponse()->getStatusCode(), $path);
        }

        // An allowed page whose service guards a mutation, and one that reports a second pause.
        $browser->request('GET', '/page/guarded');
        self::assertRedirectsTo($browser, '/account/pause/resume');
        $browser->request('GET', '/page/guarded', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        $browser->request('GET', '/page/already');
        self::assertRedirectsTo($browser, '/account/pause/resume');
        $browser->request('GET', '/page/already', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(409, $browser->getResponse()->getStatusCode());
        self::assertSame('PAUSE_002', json_decode($this->body($browser), true, 512, JSON_THROW_ON_ERROR)['code']);
    }

    public function testASecondPauseIsRefusedAndOnlyConfiguredDurationsAreAccepted(): void
    {
        $this->bootPause(['durations' => [7, 30]]);
        $alice = $this->member('alice@example.com');
        $bob   = $this->member('bob@example.com');

        try {
            $this->pauses()->pause($alice, 90);
            self::fail('90 days is not configured');
        } catch (InvalidPauseDurationException $e) {
            self::assertSame([7, 30], $e->allowed);
        }
        try {
            $this->pauses()->pause($alice, 7, $bob);
            self::fail('pause is self-service only');
        } catch (AccountPauseUnavailableException) {
        }

        $status = $this->pauses()->pause($alice, PauseDuration::of(7, [7]), $alice);
        self::assertTrue($status->isPaused());
        try {
            $this->pauses()->pause($alice, 30, $alice);
            self::fail('already paused');
        } catch (AccountAlreadyPausedException $e) {
            self::assertSame('2026-11-08 10:00:00', $e->pausedUntil?->format('Y-m-d H:i:s'));
        }
        self::assertCount(1, $this->log()->of(AccountPausedEvent::class), 'events only for the winner');
        self::assertSame('2026-11-08 10:00:00', $this->fresh($alice)->getPausedUntil()?->format('Y-m-d H:i:s'), 'the first pause is kept');

        self::assertTrue($this->pauses()->resume($alice, $alice));
        self::assertFalse($this->pauses()->resume($alice, $alice), 'resume is idempotent');
        self::assertCount(1, $this->log()->of(AccountResumedEvent::class));
    }

    public function testThePausePageFailsClosedOnCsrfAndRejectsUnknownDurations(): void
    {
        $this->bootPause();
        $alice   = $this->member('alice@example.com');
        $browser = $this->signIn('alice@example.com');

        $browser->request('POST', '/account/pause', ['days' => '7', '_token' => 'forged']);
        self::assertSame(403, $browser->getResponse()->getStatusCode());

        $crawler = $browser->request('GET', '/account/pause');
        $token   = (string) $crawler->filter('input[name="_token"]')->attr('value');
        $browser->request('POST', '/account/pause', ['days' => '5', '_token' => $token]);
        self::assertSame(422, $browser->getResponse()->getStatusCode());
        $browser->request('POST', '/account/pause', ['days' => '', '_token' => $token]);
        self::assertSame(422, $browser->getResponse()->getStatusCode());
        $browser->request('POST', '/account/pause', ['_token' => $token]);
        self::assertSame(422, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString('Choose one of the offered durations.', $this->body($browser));
        self::assertNull($this->fresh($alice)->getPausedUntil());

        // The resume page fails closed too.
        $this->pauses()->pause($this->fresh($alice), 7);
        $other = $this->signIn('alice@example.com');
        $other->request('POST', '/account/pause/resume', ['csrf_only' => ['_token' => 'forged']]);
        self::assertSame(403, $other->getResponse()->getStatusCode());
        self::assertNotNull($this->fresh($alice)->getPausedUntil());
    }

    public function testThePagesAreForSignedInOwnersOfAPausableProfile(): void
    {
        $this->bootPause();
        $anonymous = $this->browser();
        $anonymous->request('GET', '/account/pause');
        self::assertRedirectsTo($anonymous, '/login');
        $anonymous->request('GET', '/account/pause/resume');
        self::assertRedirectsTo($anonymous, '/login');
    }

    public function testWorkerModeTwoAccountsInOneKernelDoNotLeak(): void
    {
        $this->bootPause();
        $alice = $this->member('alice@example.com');
        $this->member('bob@example.com');
        $this->pauses()->pause($alice, 7);
        $a = $this->signIn('alice@example.com');
        $b = $this->signIn('bob@example.com');

        for ($i = 0; $i < 3; ++$i) {
            $a->request('GET', '/page');
            self::assertSame(303, $a->getResponse()->getStatusCode());
            $b->request('GET', '/page');
            self::assertSame(200, $b->getResponse()->getStatusCode());
        }
    }

    private function fresh(Member $member): Member
    {
        $this->em()->clear();
        $fresh = $this->em()->find(Member::class, $member->getId());
        self::assertInstanceOf(Member::class, $fresh);

        return $fresh;
    }

    /**
     * @return list<mixed>
     */
    private function connectionValues(string $sql): array
    {
        return $this->em()->getConnection()->fetchFirstColumn($sql);
    }

    /**
     * Keeps the helper used (browser of a member).
     */
    protected function signedIn(string $email): KernelBrowser
    {
        return $this->signIn($email);
    }
}
