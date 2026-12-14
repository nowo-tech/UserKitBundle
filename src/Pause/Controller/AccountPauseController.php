<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Controller;

use DateTimeImmutable;
use Nowo\UserKitBundle\Attribute\AllowedWhilePaused;
use Nowo\UserKitBundle\Model\PausableAccountInterface;
use Nowo\UserKitBundle\NowoUserKitBundle;
use Nowo\UserKitBundle\Pause\AccountPauseManagerInterface;
use Nowo\UserKitBundle\Pause\AccountPauseSettings;
use Nowo\UserKitBundle\Pause\Exception\AccountAlreadyPausedException;
use Nowo\UserKitBundle\Pause\PauseDuration;
use Nowo\UserKitBundle\Pause\RecentAuthenticationCheckerInterface;
use Nowo\UserKitBundle\Pause\Ui\AccountPausePages;
use Nowo\UserKitBundle\Profile\ProfileRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

use function is_scalar;
use function ltrim;

/**
 * 1.25.0: the account pause pages (self-service only, Q-UP-8: the signed-in owner, never another user's id in the URL).
 * Routes come only from the `nowo_user_kit_account_pause` route loader.
 *
 * - `GET|POST ''`: "Pause my account" — the configured durations, what a pause does; on a valid POST (FormKit CSRF,
 *   fail closed: 403; optional recent-authentication check, Q-UP-7) the account is paused, every session is revoked
 *   (this one too, Q-UP-3: the browser is signed out at once) and the browser goes to the resume page, which asks to
 *   sign in again.
 * - `GET|POST /resume`: "Your account is paused" — until when, "Resume my account" (CSRF); the session goes on.
 *
 * Both pages are allowed while the account is paused. Responses are `private, no-store`.
 */
#[AllowedWhilePaused]
final class AccountPauseController extends AbstractController
{
    public function __construct(
        private readonly AccountPauseManagerInterface $pauses,
        private readonly AccountPausePages $pages,
        private readonly ProfileRegistry $profiles,
        private readonly TokenStorageInterface $tokens,
        private readonly RequestStack $requests,
        private readonly ?RecentAuthenticationCheckerInterface $recentAuth = null,
        private readonly bool $requireRecentAuth = false,
        private readonly string $afterResumePath = '/',
        private readonly ?string $cancelPath = null,
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    /**
     * "Pause my account".
     */
    #[Route(path: '', name: AccountPausePages::ROUTE_PAUSE, methods: ['GET', 'POST'])]
    public function pause(Request $request): Response
    {
        [$user, $settings] = $this->owner();
        if ($this->pauses->status($user)->isPaused()) {
            return $this->noStore($this->redirectToRoute(AccountPausePages::ROUTE_RESUME, [], Response::HTTP_SEE_OTHER));
        }
        $form = $this->pages->pauseForm($settings->durations);
        $form->handleRequest($request);
        if (!$form->isSubmitted() && !$request->isMethod('POST')) {
            return $this->renderPause($form);
        }
        // A POST without any duration is not "submitted" for an unnamed form: nothing is chosen, nothing is paused.
        $duration = null;
        if ($form->isSubmitted()) {
            $this->requireCsrf($form);
            $duration = $this->duration($form, $settings);
        }
        if (!$duration instanceof PauseDuration) {
            $this->flash('error', 'account_pause.error.duration');

            return $this->renderPause($form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($this->requireRecentAuth && $this->recentAuth?->isRecentlyAuthenticated($user) !== true) {
            $this->flash('error', 'account_pause.error.recent_auth');

            return $this->renderPause($form, Response::HTTP_FORBIDDEN);
        }
        try {
            $status = $this->pauses->pause($user, $duration, $user);
        } catch (AccountAlreadyPausedException) {
            return $this->noStore($this->redirectToRoute(AccountPausePages::ROUTE_RESUME, [], Response::HTTP_SEE_OTHER));
        }
        // Q-UP-3: this session is revoked too; sign the browser out now rather than on its next request.
        $this->tokens->setToken(null);
        if ($request->hasSession()) {
            $request->getSession()->invalidate();
        }
        $this->flash('success', 'account_pause.flash.paused', ['%until%' => $this->until($status->pausedUntil)]);

        return $this->noStore($this->redirectToRoute(AccountPausePages::ROUTE_RESUME, [], Response::HTTP_SEE_OTHER));
    }

    /**
     * "Your account is paused" / resume.
     */
    #[Route(path: '/resume', name: AccountPausePages::ROUTE_RESUME, methods: ['GET', 'POST'])]
    public function resume(Request $request): Response
    {
        [$user] = $this->owner();
        $status = $this->pauses->status($user);
        if (!$status->isPaused() || !$status->pausedUntil instanceof DateTimeImmutable) {
            return $this->afterResume($request);
        }
        $form = $this->pages->resumeForm();
        $form->handleRequest($request);
        if (!$form->isSubmitted()) {
            return $this->noStore($this->render($this->pages->template('resume'), ['page' => $this->pages->resumePage($status->pausedUntil, $form->createView())]));
        }
        $this->requireCsrf($form);
        if ($this->pauses->resume($user, $user)) {
            $this->flash('success', 'account_pause.flash.resumed');
        }

        return $this->afterResume($request);
    }

    /**
     * The signed-in owner and the pause settings of their profile (404 when the profile does not enable the pause).
     *
     * @return array{PausableAccountInterface, AccountPauseSettings}
     */
    private function owner(): array
    {
        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof UserInterface || !$this->requests->getMainRequest()?->attributes->has('_firewall_context')) {
            throw new AccessDeniedException('Sign in to pause or resume the account.');
        }
        $settings = $this->profiles->resolveForObject($user)?->accountPause;
        if (!$user instanceof PausableAccountInterface || !$settings instanceof AccountPauseSettings || !$settings->enabled) {
            throw new NotFoundHttpException('The account pause is not available.');
        }

        return [$user, $settings];
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function duration(FormInterface $form, AccountPauseSettings $settings): ?PauseDuration
    {
        if (!$form->isValid()) {
            return null;
        }
        $days = $form->get(AccountPausePages::FIELD_DAYS)->getData();
        if (!is_scalar($days) || (string) $days === '') {
            return null;
        }

        // The choice only offers the configured durations; PauseDuration checks them again.
        return PauseDuration::of((int) $days, $settings->durations);
    }

    /**
     * Fail closed: a missing or invalid CSRF token (an error on the root form) is a 403.
     *
     * @param FormInterface<mixed> $form
     */
    private function requireCsrf(FormInterface $form): void
    {
        if ($form->getErrors()->count() > 0) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function renderPause(FormInterface $form, int $status = Response::HTTP_OK): Response
    {
        $response = $this->render($this->pages->template('pause'), [
            'page' => $this->pages->pausePage($form->createView(), $this->cancelPath),
        ]);
        $response->setStatusCode($status);

        return $this->noStore($response);
    }

    private function afterResume(Request $request): RedirectResponse
    {
        $response = new RedirectResponse($request->getBaseUrl() . '/' . ltrim($this->afterResumePath, '/'), Response::HTTP_SEE_OTHER);
        $this->noStore($response);

        return $response;
    }

    /**
     * @param array<string, string> $params
     */
    private function flash(string $type, string $key, array $params = []): void
    {
        $this->addFlash($type, $this->translator?->trans($key, $params, NowoUserKitBundle::TRANSLATION_DOMAIN) ?? $key);
    }

    private function until(?DateTimeImmutable $until): string
    {
        return $until instanceof DateTimeImmutable ? $until->format('Y-m-d H:i') . ' UTC' : '';
    }

    private function noStore(Response $response): Response
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
