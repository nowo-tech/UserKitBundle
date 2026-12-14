<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Unit\Pause;

use DateTimeImmutable;
use Nowo\UserKitBundle\Pause\AccountPauseManager;
use Nowo\UserKitBundle\Pause\Exception\AccountAlreadyPausedException;
use Nowo\UserKitBundle\Pause\Exception\AccountPausedException;
use Nowo\UserKitBundle\Pause\Http\PausedAccountListener;
use Nowo\UserKitBundle\Profile\ProfileRegistry;
use Nowo\UserKitBundle\Session\SessionInvalidatorInterface;
use Nowo\UserKitBundle\Tests\Support\ProfileRegistryFactory;
use Nowo\UserKitBundle\Tests\Unit\Pause\Fixtures\InMemoryPauseStore;
use Nowo\UserKitBundle\Tests\Unit\Pause\Fixtures\PausableUser;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Request gate edges: which requests it looks at, the controller forms it understands, JSON detection, the redirect
 * fallbacks and the exception answers.
 */
final class PausedAccountListenerTest extends TestCase
{
    private InMemoryPauseStore $store;

    private TokenStorage $tokens;

    private PausableUser $user;

    protected function setUp(): void
    {
        $this->store  = new InMemoryPauseStore();
        $this->tokens = new TokenStorage();
        $this->user   = new PausableUser('1', new DateTimeImmutable('2026-11-01 10:00:00'), new DateTimeImmutable('2026-11-08 10:00:00'));
        $this->tokens->setToken(new UsernamePasswordToken($this->user, 'main'));
    }

    public function testRequestsTheGateIgnores(): void
    {
        $listener = $this->listener();
        $kernel   = $this->createMock(HttpKernelInterface::class);

        $sub = new RequestEvent($kernel, $this->request('/page'), HttpKernelInterface::SUB_REQUEST);
        $listener->onKernelRequest($sub);
        self::assertNull($sub->getResponse(), 'sub request');

        $noFirewall = new RequestEvent($kernel, Request::create('/page'), HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($noFirewall);
        self::assertNull($noFirewall->getResponse(), 'no firewall');

        $security = $this->createMock(Security::class);
        $security->method('getFirewallConfig')->willReturn(new FirewallConfig('public', 'checker', securityEnabled: false));
        $unsecured = $this->main('/page');
        $this->listener(security: $security)->onKernelRequest($unsecured);
        self::assertNull($unsecured->getResponse(), 'firewall without security');

        $this->tokens->setToken(new UsernamePasswordToken(new InMemoryUser('x', null), 'main'));
        $plain = $this->main('/page');
        $listener->onKernelRequest($plain);
        self::assertNull($plain->getResponse(), 'not pausable');

        $this->tokens->setToken(new UsernamePasswordToken($this->user, 'main'));
        $off = $this->main('/page');
        $this->listener(registry: ProfileRegistryFactory::single(PausableUser::class))->onKernelRequest($off);
        self::assertNull($off->getResponse(), 'profile without pause');

        $this->user->pausedUntil = null;
        $active                  = $this->main('/page');
        $listener->onKernelRequest($active);
        self::assertNull($active->getResponse(), 'active');
    }

    public function testOnlyTheListedFrameworkRoutesPass(): void
    {
        foreach (['_wdt', '_wdt_stylesheet', '_preview_error', '_profiler', '_profiler_search_results'] as $route) {
            $event = $this->main('/_x', $route);
            $this->listener()->onKernelRequest($event);
            self::assertNull($event->getResponse(), $route);
        }
        // Audit QUA-1: API Platform operations and host routes starting with "_" are gated like any other route.
        foreach (['_api_/things/{id}{._format}_patch', '_foo', '_logout_main'] as $route) {
            $event = $this->main('/api/things/1', $route);
            $this->listener()->onKernelRequest($event);
            self::assertSame(403, $event->getResponse()?->getStatusCode(), $route);
        }

        $security = $this->createMock(Security::class);
        $security->method('getFirewallConfig')->willReturn(new FirewallConfig('main', 'checker'));
        $logout = $this->main('/logout', '_logout_main');
        $this->listener(security: $security)->onKernelRequest($logout);
        self::assertNull($logout->getResponse(), 'the firewall\'s own logout route');
        $other = $this->main('/logout', '_logout_admin');
        $this->listener(security: $security)->onKernelRequest($other);
        self::assertSame(303, $other->getResponse()?->getStatusCode(), 'another firewall\'s logout route');
    }

    public function testAPausedImpersonatorIsGatedToo(): void
    {
        $active = new PausableUser('2');
        $this->tokens->setToken(new SwitchUserToken($active, 'main', ['ROLE_USER'], new UsernamePasswordToken($this->user, 'main', ['ROLE_ADMIN'])));
        $event = $this->main('/page', 'x');
        $this->listener()->onKernelRequest($event);
        self::assertSame(303, $event->getResponse()?->getStatusCode(), 'the impersonator is paused');

        // Audit QUA-v-1: the real exit is answered by the firewall's SwitchUserListener before the gate. A query that
        // only looks like the default exit (e.g. with a custom switch_user.parameter) reaches the gate and is gated.
        $exit = $this->main('/page', 'x');
        $exit->getRequest()->query->set('_switch_user', '_exit');
        $this->listener()->onKernelRequest($exit);
        self::assertSame(303, $exit->getResponse()?->getStatusCode(), 'no exception for a look-alike exit');

        $this->user->pausedUntil = null;
        $fine                    = $this->main('/page', 'x');
        $this->listener()->onKernelRequest($fine);
        self::assertNull($fine->getResponse(), 'neither account is paused');
    }

    public function testOtherControllerShapesAreBlocked(): void
    {
        $listener = $this->listener();
        foreach ([stdClass::class, [new stdClass(), 'x'], ['a'], [self::class, 1], 'no-colons', static fn (): Response => new Response()] as $controller) {
            $event = $this->main('/x', 'x', $controller);
            $listener->onKernelRequest($event);
            self::assertSame(303, $event->getResponse()?->getStatusCode());
        }
    }

    public function testRedirectFallbacks(): void
    {
        $event = $this->main('/x', 'x');
        $this->listener(urls: false)->onKernelRequest($event);
        self::assertSame(403, $event->getResponse()?->getStatusCode(), 'no router');

        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->method('generate')->willThrowException(new RouteNotFoundException('none'));
        $event = $this->main('/x', 'x');
        $this->listener(urls: $urls)->onKernelRequest($event);
        self::assertSame(403, $event->getResponse()?->getStatusCode(), 'missing redirect route');
        self::assertSame('The account is paused.', $event->getResponse()->getContent());
    }

    public function testJsonDetection(): void
    {
        $listener = $this->listener();
        $api      = $this->main('/api/v1/things', 'x');
        $listener->onKernelRequest($api);
        self::assertSame(403, $api->getResponse()?->getStatusCode());
        self::assertSame('application/problem+json', $api->getResponse()->headers->get('Content-Type'));

        $format = $this->main('/things', 'x');
        $format->getRequest()->setRequestFormat('json');
        $listener->onKernelRequest($format);
        self::assertSame(403, $format->getResponse()?->getStatusCode());
    }

    public function testExceptionAnswers(): void
    {
        $listener = $this->listener();
        $kernel   = $this->createMock(HttpKernelInterface::class);

        $other = new ExceptionEvent($kernel, $this->request('/x'), HttpKernelInterface::MAIN_REQUEST, new RuntimeException('x'));
        $listener->onKernelException($other);
        self::assertNull($other->getResponse());

        $this->tokens->setToken(null);
        $paused = new ExceptionEvent($kernel, $this->request('/x', 'x'), HttpKernelInterface::MAIN_REQUEST, new AccountPausedException());
        $listener->onKernelException($paused);
        self::assertSame(303, $paused->getResponse()?->getStatusCode(), 'default settings without a pausable user');

        $again = new ExceptionEvent($kernel, $this->request('/x', 'x'), HttpKernelInterface::MAIN_REQUEST, new AccountAlreadyPausedException());
        $this->listener(urls: false)->onKernelException($again);
        self::assertSame(409, $again->getResponse()?->getStatusCode());
        self::assertSame('The account is already paused.', $again->getResponse()->getContent());
    }

    private function listener(?ProfileRegistry $registry = null, ?Security $security = null, UrlGeneratorInterface|false|null $urls = null): PausedAccountListener
    {
        $registry ??= ProfileRegistryFactory::single(PausableUser::class, ['account_pause' => [
            'enabled' => true, 'durations' => [7], 'allowed_routes' => [], 'redirect_route' => 'resume', 'api_path_prefixes' => ['', '/api/'], 'block_sign_in' => false, 'lazy_end' => true,
        ]]);
        if ($urls === null) {
            $urls = $this->createMock(UrlGeneratorInterface::class);
            $urls->method('generate')->willReturn('/resume');
        }
        $manager = new AccountPauseManager($registry, $this->store, new MockClock('2026-11-02 10:00:00'), $this->createMock(SessionInvalidatorInterface::class));

        return new PausedAccountListener($manager, $registry, $this->store, $this->tokens, $security, $urls === false ? null : $urls);
    }

    private function main(string $path, ?string $route = null, mixed $controller = null): RequestEvent
    {
        return new RequestEvent($this->createMock(HttpKernelInterface::class), $this->request($path, $route, $controller), HttpKernelInterface::MAIN_REQUEST);
    }

    private function request(string $path, ?string $route = null, mixed $controller = null): Request
    {
        $request = Request::create($path);
        $request->attributes->set('_firewall_context', 'security.firewall.map.context.main');
        if ($route !== null) {
            $request->attributes->set('_route', $route);
        }
        if ($controller !== null) {
            $request->attributes->set('_controller', $controller);
        }

        return $request;
    }
}
