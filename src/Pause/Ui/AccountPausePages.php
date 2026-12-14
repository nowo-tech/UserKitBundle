<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Ui;

use DateTimeImmutable;
use DateTimeInterface;
use Nowo\FormKitBundle\Form\CsrfOnlyFormFactory;
use Nowo\UiKitBundle\View\FormPage;
use Nowo\UiKitBundle\View\Label;
use Nowo\UiKitBundle\View\PageHeader;
use Nowo\UserKitBundle\NowoUserKitBundle;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function is_string;

/**
 * 1.25.0: UiKit page contract (REQ-UI-003) of the account pause pages: templates (`account_pause_ui.templates.<page>`),
 * layout (`account_pause_ui.layout_template`, null = `nowo_ui_kit.layouts.admin`), the FormKit forms (CSRF, the
 * duration choice of the profile) and the {@see FormPage} view models (primary action first). Plain data in, immutable
 * view models out (worker safe).
 */
final readonly class AccountPausePages
{
    public const BUNDLE = NowoUserKitBundle::TRANSLATION_DOMAIN;

    /** Page ids accepted by `account_pause_ui.templates` (page id => default template). */
    public const TEMPLATES = [
        'pause'  => '@NowoUserKitBundle/pause/pause.html.twig',
        'resume' => '@NowoUserKitBundle/pause/resume.html.twig',
    ];

    public const ROUTE_PAUSE = 'nowo_user_kit_account_pause';

    public const ROUTE_RESUME = 'nowo_user_kit_account_pause_resume';

    public const CSRF_PAUSE = 'nowo_user_kit_account_pause';

    public const CSRF_RESUME = 'nowo_user_kit_account_pause_resume';

    /** Field of the duration choice (days). */
    public const FIELD_DAYS = 'days';

    /**
     * @param array<string, string> $templates `account_pause_ui.templates`
     */
    public function __construct(
        private UrlGeneratorInterface $urls,
        private CsrfOnlyFormFactory $csrfForms,
        private ?string $layoutTemplate = null,
        private array $templates = [],
    ) {
    }

    /**
     * Translation key of the bundle domain as a UiKit label.
     *
     * @param array<string, int|string> $params
     */
    public static function label(string $key, array $params = []): Label
    {
        return new Label($key, NowoUserKitBundle::TRANSLATION_DOMAIN, $params);
    }

    /**
     * Template of a page: the `account_pause_ui.templates.<page>` override, else the bundle template.
     */
    public function template(string $page): string
    {
        $override = $this->templates[$page] ?? null;

        return is_string($override) && $override !== '' ? $override : self::TEMPLATES[$page] ?? $page;
    }

    /**
     * Layout the scaffolds extend (null = `nowo_ui_layout.admin`).
     */
    public function layout(): ?string
    {
        return $this->layoutTemplate === '' ? null : $this->layoutTemplate;
    }

    /**
     * The pause form: one required radio group of the configured durations, FormKit CSRF.
     *
     * @param list<int> $durations
     *
     * @return FormInterface<mixed>
     */
    public function pauseForm(array $durations): FormInterface
    {
        $choices = [];
        foreach ($durations as $days) {
            $choices['account_pause.pause.days.' . $days] = (string) $days;
        }

        return $this->csrfForms->createWithFields(
            $this->urls->generate(self::ROUTE_PAUSE),
            self::CSRF_PAUSE,
            [self::FIELD_DAYS => null],
            fieldTypes: [self::FIELD_DAYS => 'choice'],
            fieldOptions: [self::FIELD_DAYS => [
                'choices'                       => $choices,
                'expanded'                      => true,
                'multiple'                      => false,
                'required'                      => true,
                'label'                         => 'account_pause.pause.days.label',
                'translation_domain'            => self::BUNDLE,
                'choice_translation_domain'     => self::BUNDLE,
                'choice_label'                  => static fn (string $days): string => 'account_pause.pause.days.choice',
                'choice_translation_parameters' => static fn (string $days): array => ['%count%' => (int) $days],
                'attr'                          => ['data-testid' => 'nowo-user-kit-account-pause-days'],
            ]],
        );
    }

    /**
     * The resume form (CSRF only).
     *
     * @return FormInterface<mixed>
     */
    public function resumeForm(): FormInterface
    {
        return $this->csrfForms->createNamed($this->urls->generate(self::ROUTE_RESUME), self::CSRF_RESUME);
    }

    /**
     * "Pause my account": what a pause does, the duration choice, "Pause my account" first, then Cancel.
     */
    public function pausePage(FormView $form, ?string $cancelHref = null): FormPage
    {
        return new FormPage(
            new PageHeader(self::label('account_pause.pause.title'), self::label('account_pause.pause.intro')),
            $form,
            submitLabel: self::label('account_pause.pause.submit'),
            cancelHref: $cancelHref,
            bundle: self::BUNDLE,
            layout: $this->layout(),
            attributes: ['data-testid' => 'nowo-user-kit-account-pause'],
        );
    }

    /**
     * "Your account is paused": until when, "Resume my account" (the only action of the page).
     */
    public function resumePage(DateTimeImmutable $pausedUntil, FormView $form): FormPage
    {
        $until = $pausedUntil->format('Y-m-d H:i') . ' UTC';

        return new FormPage(
            new PageHeader(self::label('account_pause.resume.title'), self::label('account_pause.resume.intro', ['%until%' => $until])),
            $form,
            submitLabel: self::label('account_pause.resume.submit'),
            bundle: self::BUNDLE,
            layout: $this->layout(),
            attributes: ['data-testid' => 'nowo-user-kit-account-resume', 'data-paused-until' => $pausedUntil->format(DateTimeInterface::ATOM)],
        );
    }
}
