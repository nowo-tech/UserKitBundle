<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Http;

use DateTimeImmutable;
use DateTimeInterface;
use Nowo\UserKitBundle\Attribute\AllowedWhilePaused;
use Nowo\UserKitBundle\Model\PausableAccountInterface;
use Nowo\UserKitBundle\Pause\AccountPauseManagerInterface;
use Nowo\UserKitBundle\Pause\AccountPauseSettings;
use Nowo\UserKitBundle\Pause\AccountPauseStoreInterface;
use Nowo\UserKitBundle\Pause\Event\PausedRequestBlockedEvent;
use Nowo\UserKitBundle\Pause\Exception\AccountAlreadyPausedException;
use Nowo\UserKitBundle\Pause\Exception\AccountPausedException;
use Nowo\UserKitBundle\Pause\PausedRequest;
use Nowo\UserKitBundle\Pause\PausedRequestPolicyInterface;
use Nowo\UserKitBundle\Profile\ProfileRegistry;
use Nowo\UserKitBundle\Profile\ProfileSettings;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

use function class_exists;
use function count;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function method_exists;
use function str_contains;
use function str_starts_with;

/**
 * 1.25.0: the request gate of paused accounts (`kernel.request`, after the firewall and the session registry).
 *
 * Main requests behind a firewall with security enabled only (worker mode: the token storage only reflects the current
 * visitor there). For a signed-in {@see PausableAccountInterface} user whose profile enables the pause:
 * 1. a pause that ended on its own is cleared (`lazy_end`, once) and the request goes on;
 * 2. a running pause lets through, in this order: the {@see PausedRequestPolicyInterface} decision, the framework
 *    routes of {@see self::FRAMEWORK_ROUTES} / {@see self::FRAMEWORK_ROUTE_PREFIXES} and the firewall's
 *    `_logout_<firewall>` (an exact list: other `_…` routes, such as API Platform's `_api_*`, are gated, audit QUA-1),
 *    the bundle's pause pages, `redirect_route`, `allowed_routes`, a controller marked
 *    {@see AllowedWhilePaused}; the firewall's logout and sign-in paths answer before this gate;
 * 3. any other request is answered with a 403 problem (`PAUSE_001`, JSON: an `api_path_prefixes` path, a JSON `Accept`
 *    or body) or a 303 redirect to `redirect_route` (HTML; a plain 403 when that route does not exist).
 *
 * An impersonation (`switch_user`) is gated by both accounts: a paused impersonator reaches only the allowed routes
 * and `?_switch_user=_exit` (audit QUA-2).
 *
 * {@see self::onKernelException()} answers {@see AccountPausedException} (403 / redirect) and
 * {@see AccountAlreadyPausedException} (409 `PAUSE_002` / redirect) the same way. Stateless.
 */
final readonly class PausedAccountListener
{
    /** `type` of the problem document of a paused account (RFC 9457). */
    public const PROBLEM_TYPE = 'urn:nowo:user-kit:problem:account-paused';

    /** `type` of the problem document of a second pause. */
    public const PROBLEM_TYPE_ALREADY_PAUSED = 'urn:nowo:user-kit:problem:account-already-paused';

    /** Framework routes a paused account may always reach (exact names). */
    public const FRAMEWORK_ROUTES = ['_wdt', '_wdt_stylesheet', '_preview_error'];

    /** Framework route name prefixes a paused account may always reach (the web profiler). */
    public const FRAMEWORK_ROUTE_PREFIXES = ['_profiler'];

    /** Route name Symfony gives a firewall's logout path that is not a route of the application: + firewall name. */
    public const LOGOUT_ROUTE_PREFIX = '_logout_';

    /** Query value that ends an impersonation (`switch_user` default parameter). */
    private const SWITCH_USER_PARAMETER = '_switch_user';

    private const SWITCH_USER_EXIT = '_exit';

    /** `kernel.request` priority: after the firewall (8) and the session registry checks (6). */
    public const PRIORITY = 5;

    /**
     * @param list<string> $bundleRoutes routes of the bundle's pause pages (always allowed)
     */
    public function __construct(
        private AccountPauseManagerInterface $pauses,
        private ProfileRegistry $profiles,
        private AccountPauseStoreInterface $store,
        private TokenStorageInterface $tokens,
        private ?Security $security = null,
        private ?UrlGeneratorInterface $urls = null,
        private ?PausedRequestPolicyInterface $policy = null,
        private ?EventDispatcherInterface $dispatcher = null,
        private array $bundleRoutes = [],
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$this->isBehindSecuredFirewall($request)) {
            return;
        }
        $token = $this->tokens->getToken();
        $users = [$token?->getUser()];
        if ($token instanceof SwitchUserToken) {
            if ($request->query->get(self::SWITCH_USER_PARAMETER) === self::SWITCH_USER_EXIT) {
                return;
            }
            $users[] = $token->getOriginalToken()->getUser();
        }
        foreach ($users as $user) {
            if ($this->gate($event, $request, $user)) {
                return;
            }
        }
    }

    /**
     * Gates the request for one account; true when it answered the request.
     */
    private function gate(RequestEvent $event, Request $request, mixed $user): bool
    {
        if (!$user instanceof PausableAccountInterface) {
            return false;
        }
        $profile  = $this->profiles->resolveForObject($user);
        $settings = $profile?->accountPause;
        if (!$profile instanceof ProfileSettings || !$settings instanceof AccountPauseSettings || !$settings->enabled) {
            return false;
        }
        $status = $this->pauses->status($user);
        if ($status->isEnded()) {
            if ($settings->lazyEnd) {
                $this->pauses->endIfExpired($user);
            }

            return false;
        }
        if (!$status->isPaused() || $this->isAllowed($request, $settings, $profile->name)) {
            return false;
        }
        $this->dispatcher?->dispatch(new PausedRequestBlockedEvent((string) $this->store->idOf($user), $profile->name, $this->route($request)));
        $event->setResponse($this->blocked($request, $settings, $status->pausedUntil));

        return true;
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof AccountPausedException && !$exception instanceof AccountAlreadyPausedException) {
            return;
        }
        $request  = $event->getRequest();
        $user     = $this->tokens->getToken()?->getUser();
        $settings = $user instanceof PausableAccountInterface ? $this->profiles->resolveForObject($user)?->accountPause : null;
        $settings = $settings instanceof AccountPauseSettings ? $settings : new AccountPauseSettings();
        if ($exception instanceof AccountPausedException) {
            $event->setResponse($this->blocked($request, $settings, $exception->pausedUntil));

            return;
        }
        $event->setResponse($this->wantsJson($request, $settings)
            ? $this->problem(409, self::PROBLEM_TYPE_ALREADY_PAUSED, 'Account already paused', AccountAlreadyPausedException::CODE, $exception->pausedUntil)
            : $this->redirect($request, $settings) ?? $this->plain(409));
    }

    private function isAllowed(Request $request, AccountPauseSettings $settings, string $profile): bool
    {
        $route    = $this->route($request);
        $firewall = $this->security?->getFirewallConfig($request)?->getName();
        $decision = $this->policy?->isAllowedWhilePaused(new PausedRequest(
            $route,
            $request->getPathInfo(),
            $request->getMethod(),
            $firewall,
            $profile,
        ));
        if ($decision !== null) {
            return $decision;
        }
        if ($route !== null && ($this->isFrameworkRoute($route, $firewall) || $route === $settings->redirectRoute || in_array($route, $this->bundleRoutes, true) || in_array($route, $settings->allowedRoutes, true))) {
            return true;
        }

        return $this->controllerAllows($request->attributes->get('_controller'));
    }

    /**
     * The exact framework routes (audit QUA-1): never every `_…` name, API Platform names its operations `_api_*`.
     */
    private function isFrameworkRoute(string $route, ?string $firewall): bool
    {
        if (in_array($route, self::FRAMEWORK_ROUTES, true) || ($firewall !== null && $route === self::LOGOUT_ROUTE_PREFIX . $firewall)) {
            return true;
        }
        foreach (self::FRAMEWORK_ROUTE_PREFIXES as $prefix) {
            if (str_starts_with($route, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the matched controller (class or method) carries {@see AllowedWhilePaused}.
     */
    private function controllerAllows(mixed $controller): bool
    {
        if (is_string($controller) && str_contains($controller, '::')) {
            $controller = explode('::', $controller, 2);
        } elseif (is_string($controller) && class_exists($controller) && method_exists($controller, '__invoke')) {
            $controller = [$controller, '__invoke'];
        }
        if (!is_array($controller) || count($controller) !== 2 || !is_string($controller[1])) {
            return false;
        }
        [$class, $method] = $controller;
        try {
            $reflection = new ReflectionClass($class);
            if ($reflection->getAttributes(AllowedWhilePaused::class) !== []) {
                return true;
            }

            return (new ReflectionMethod($reflection->getName(), $method))->getAttributes(AllowedWhilePaused::class) !== [];
        } catch (ReflectionException) {
            return false;
        }
    }

    private function blocked(Request $request, AccountPauseSettings $settings, ?DateTimeImmutable $pausedUntil): Response
    {
        if ($this->wantsJson($request, $settings)) {
            return $this->problem(403, self::PROBLEM_TYPE, 'Account paused', AccountPausedException::CODE, $pausedUntil);
        }

        return $this->redirect($request, $settings) ?? $this->plain(403);
    }

    private function redirect(Request $request, AccountPauseSettings $settings): ?Response
    {
        if (!$this->urls instanceof UrlGeneratorInterface || $this->route($request) === $settings->redirectRoute) {
            return null;
        }
        try {
            $url = $this->urls->generate($settings->redirectRoute);
        } catch (RoutingException) {
            return null;
        }

        return $this->private(new RedirectResponse($url, Response::HTTP_SEE_OTHER));
    }

    private function wantsJson(Request $request, AccountPauseSettings $settings): bool
    {
        foreach ($settings->apiPathPrefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($request->getPathInfo(), $prefix)) {
                return true;
            }
        }
        $accept = (string) $request->headers->get('Accept', '');

        return str_contains($accept, 'json') || $request->getContentTypeFormat() === 'json' || $request->getRequestFormat(null) === 'json';
    }

    private function problem(int $status, string $type, string $title, string $code, ?DateTimeImmutable $pausedUntil): Response
    {
        return $this->private(new JsonResponse([
            'type'        => $type,
            'title'       => $title,
            'status'      => $status,
            'code'        => $code,
            'pausedUntil' => $pausedUntil?->format(DateTimeInterface::ATOM),
        ], $status, ['Content-Type' => 'application/problem+json', 'X-Pause-Code' => $code]));
    }

    private function plain(int $status): Response
    {
        return $this->private(new Response($status === 409 ? 'The account is already paused.' : 'The account is paused.', $status, ['Content-Type' => 'text/plain; charset=UTF-8']));
    }

    private function private(Response $response): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    private function route(Request $request): ?string
    {
        $route = $request->attributes->get('_route');

        return is_string($route) && $route !== '' ? $route : null;
    }

    /**
     * Without a kernel reset between requests (worker mode), the token storage only reflects the current visitor on
     * requests handled by a firewall with security enabled.
     */
    private function isBehindSecuredFirewall(Request $request): bool
    {
        if (!$request->attributes->has('_firewall_context')) {
            return false;
        }

        return !$this->security instanceof Security || $this->security->getFirewallConfig($request)?->isSecurityEnabled() === true;
    }
}
