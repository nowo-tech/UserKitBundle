<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use Nowo\FormKitBundle\Form\Constraint\ConstraintDefinitionFactory;
use Nowo\FormKitBundle\Form\CsrfOnlyFormFactory;
use Nowo\FormKitBundle\Form\FormOptionsMerger;
use Nowo\FormKitBundle\Form\FormTypeMap;
use Nowo\FormKitBundle\Form\Type\CsrfOnlyType;
use Nowo\FormKitBundle\Form\Type\HiddenFieldsCsrfType;
use Nowo\UserKitBundle\DependencyInjection\SessionsLoader;
use Nowo\UserKitBundle\Pause\Ui\AccountPausePages;
use Symfony\Component\Form\Extension\Csrf\CsrfExtension;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Page contexts of the REQ-UI-003 contract test of the account pause pages: view models from
 * {@see AccountPausePages} (the service the controller uses) with real FormKit CSRF forms.
 */
final class AccountPausePageFixtures
{
    /**
     * @return array<string, mixed>
     */
    public static function pause(?string $cancelHref = '/'): array
    {
        $pages = self::pages();

        return ['page' => $pages->pausePage($pages->pauseForm([7, 30, 90])->createView(), $cancelHref)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function resume(): array
    {
        $pages = self::pages();

        return ['page' => $pages->resumePage(new DateTimeImmutable('2026-11-08 10:00:00', new DateTimeZone('UTC')), $pages->resumeForm()->createView())];
    }

    private static function pages(): AccountPausePages
    {
        $routes = new RouteCollection();
        $routes->add(AccountPausePages::ROUTE_PAUSE, new Route('/account/pause'));
        $routes->add(AccountPausePages::ROUTE_RESUME, new Route('/account/pause/resume'));
        $profile = SessionsLoader::formKitProfile();
        unset($profile['alias']);
        /** @var array<string, array{translation_domain: string, defaults: array{attr: array<string, mixed>, row_attr: array<string, mixed>}, field_types: array<string, array<string, mixed>>}> $profiles */
        $profiles = [SessionsLoader::FORM_KIT_PROFILE => $profile + ['by_form' => []]];
        $merger   = new FormOptionsMerger($profiles, SessionsLoader::FORM_KIT_PROFILE, new ConstraintDefinitionFactory());
        $typeMap  = new FormTypeMap();
        $forms    = Forms::createFormFactoryBuilder()
            ->addExtension(new PreloadedExtension([new CsrfOnlyType($merger, $typeMap), new HiddenFieldsCsrfType($merger, $typeMap)], []))
            ->addExtension(new CsrfExtension(new FixedCsrfTokenManager()))
            ->getFormFactory();

        return new AccountPausePages(new UrlGenerator($routes, new RequestContext()), new CsrfOnlyFormFactory($forms));
    }
}
