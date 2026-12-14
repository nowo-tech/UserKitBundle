<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Integration\Contract;

use Nowo\UiKitBundle\Test\PageContractTestCase;
use Nowo\UiKitBundle\Test\PageFixture;
use Nowo\UserKitBundle\Tests\Support\AccountPausePageFixtures;

use function dirname;
use function substr_count;

/**
 * REQ-UI-003 page contract of the account pause pages (1.25.0): they extend the UiKit form scaffold; no <html>, CDN,
 * inline handler or confirm(); framework classes only through theme slots; the stub theme is reflected; no raw or
 * missing translation (strict rule); the forms keep their CSRF token field.
 */
final class AccountPausePageContractTest extends PageContractTestCase
{
    public static function pageFixtures(): iterable
    {
        yield 'pause my account' => new PageFixture('@NowoUserKitBundle/pause/pause.html.twig', AccountPausePageFixtures::pause());
        yield 'pause my account (no cancel)' => new PageFixture('@NowoUserKitBundle/pause/pause.html.twig', AccountPausePageFixtures::pause(null));
        yield 'resume' => new PageFixture('@NowoUserKitBundle/pause/resume.html.twig', AccountPausePageFixtures::resume());
    }

    public function testThePausePageOffersTheDurationsAndPutsThePrimaryActionFirst(): void
    {
        $html = $this->renderPage(new PageFixture('@NowoUserKitBundle/pause/pause.html.twig', AccountPausePageFixtures::pause()))->html;

        self::assertSame(3, substr_count($html, 'type="radio"'));
        self::assertStringContainsString('data-testid="nowo-user-kit-account-pause"', $html);
        self::assertStringContainsString('30 days', $html);
        self::assertLessThan((int) strpos($html, 'href="/"'), (int) strpos($html, 'Pause my account</button>'), 'primary action first');
    }

    public function testTheResumePageShowsTheEnd(): void
    {
        $html = $this->renderPage(new PageFixture('@NowoUserKitBundle/pause/resume.html.twig', AccountPausePageFixtures::resume()))->html;

        self::assertStringContainsString('data-paused-until="2026-11-08T10:00:00+00:00"', $html);
    }

    protected static function templatePaths(): array
    {
        return ['NowoUserKitBundle' => dirname(__DIR__, 3) . '/src/Resources/views'];
    }

    protected static function translationDirs(): array
    {
        return [dirname(__DIR__, 3) . '/src/Resources/translations'];
    }

    protected static function templatesDocument(): string
    {
        return dirname(__DIR__, 3) . '/docs/TEMPLATES.md';
    }

    protected static function strictMissingTranslations(): bool
    {
        return true;
    }
}
