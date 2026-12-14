<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\DependencyInjection;

use Nowo\UserKitBundle\Pause\AccountPauseSettings;
use Nowo\UserKitBundle\Pause\PauseDuration;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

use function array_unique;
use function count;
use function is_string;
use function str_starts_with;

/**
 * 1.25.0: `profiles.<name>.account_pause` (per profile, off by default) and `account_pause_ui` (the pause pages, one
 * set of routes for the application, like `sessions.web_ui`).
 */
final class AccountPauseConfiguration
{
    public const DEFAULT_PATH = '/account/pause';

    /**
     * The `account_pause` node of a profile.
     */
    public function profileNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('account_pause'))->getRootNode();
        $node
            ->info('Account pause (1.25.0): the owner pauses the account for one of the configured durations; every session is revoked, sign-in stays possible and only the allowed routes answer until the pause ends or the owner resumes. Off by default; needs PausableAccountInterface (PausableAccountTrait) on the user class and the session registry or a session invalidator of your own.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')
                    ->defaultFalse()
                    ->info('Enable the account pause for this profile.')
                ->end()
                ->arrayNode('durations')
                    ->info('Pause lengths offered, in days (1 to 3650, unique, at least one). A pause ends exactly days × 24 h later (UTC).')
                    ->integerPrototype()->min(PauseDuration::MIN_DAYS)->max(PauseDuration::MAX_DAYS)->end()
                    ->defaultValue([7, 30, 90])
                    ->requiresAtLeastOneElement()
                    ->validate()
                        ->ifTrue(static fn (array $days): bool => count(array_unique($days)) !== count($days))
                        ->thenInvalid('nowo_user_kit account_pause.durations must not repeat a value (got %s).')
                    ->end()
                ->end()
                ->arrayNode('allowed_routes')
                    ->info('Routes a paused account may still reach (account deletion, data export, legal pages…), besides the bundle\'s pause pages, redirect_route, the framework routes _wdt, _wdt_stylesheet, _preview_error, _profiler* and _logout_<firewall> (other _… routes, e.g. API Platform\'s _api_*, are gated), and controllers marked #[AllowedWhilePaused]. The firewall\'s own logout and sign-in check paths answer before the gate.')
                    ->scalarPrototype()->cannotBeEmpty()->end()
                    ->defaultValue([])
                ->end()
                ->scalarNode('redirect_route')
                    ->defaultValue(AccountPauseSettings::DEFAULT_REDIRECT_ROUTE)
                    ->cannotBeEmpty()
                    ->info('Where a blocked HTML request is redirected (303). Default: the bundle\'s resume page (account_pause_ui); without the pages, name a route of yours.')
                ->end()
                ->arrayNode('api_path_prefixes')
                    ->info('Path prefixes answered with a 403 problem (application/problem+json, code PAUSE_001) instead of a redirect; requests that accept or send JSON are answered the same way.')
                    ->scalarPrototype()->end()
                    ->defaultValue(['/api/'])
                    ->validate()
                        ->ifTrue(static function (array $prefixes): bool {
                            foreach ($prefixes as $prefix) {
                                if (!is_string($prefix) || !str_starts_with($prefix, '/')) {
                                    return true;
                                }
                            }

                            return false;
                        })
                        ->thenInvalid('nowo_user_kit account_pause.api_path_prefixes entries must start with "/" (got %s).')
                    ->end()
                ->end()
                ->booleanNode('block_sign_in')
                    ->defaultFalse()
                    ->info('Refuse the sign-in of a paused account (needs account_status.enabled). Off by default: the owner signs in to resume or delete the account.')
                ->end()
                ->booleanNode('lazy_end')
                    ->defaultTrue()
                    ->info('Clear the columns of a pause that ended on its own on the first request of the account after the end (one AccountPauseEndedEvent). The pause ends at its instant either way.')
                ->end()
            ->end();

        return $node;
    }

    /**
     * The `account_pause_ui` node (root).
     */
    public function uiNode(): ArrayNodeDefinition
    {
        $node = (new TreeBuilder('account_pause_ui'))->getRootNode();
        $node
            ->info('Account pause pages (1.25.0; UiKit form scaffold, FormKit CSRF). Mount them with the nowo_user_kit_account_pause route loader.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')
                    ->defaultFalse()
                    ->info('Register "Pause my account" and the resume page (needs Twig, UiKit, FormKit and form CSRF, and a profile with account_pause.enabled).')
                ->end()
                ->scalarNode('path')
                    ->defaultValue(self::DEFAULT_PATH)
                    ->info('URL of "Pause my account" (the resume page is <path>/resume), inside a stateful firewall.')
                    ->validate()->ifTrue(static fn (mixed $p): bool => !is_string($p) || !str_starts_with($p, '/') || $p === '/')->thenInvalid('nowo_user_kit.account_pause_ui.path must start with "/" and not be "/" (got %s).')->end()
                ->end()
                ->booleanNode('require_recent_auth')
                    ->defaultFalse()
                    ->info('Ask your RecentAuthenticationCheckerInterface service before pausing (alias the interface; the container refuses this switch without it).')
                ->end()
                ->scalarNode('after_resume_path')
                    ->defaultValue('/')
                    ->cannotBeEmpty()
                    ->info('Path the browser goes to after a resume (or when the account is not paused).')
                ->end()
                ->scalarNode('cancel_path')
                    ->defaultNull()
                    ->info('Path of the Cancel link of "Pause my account" (null: no Cancel link).')
                ->end()
                ->scalarNode('layout_template')
                    ->defaultNull()
                    ->info('Layout the pages extend (null = nowo_ui_kit.layouts.admin).')
                ->end()
                ->arrayNode('templates')
                    ->info('Per-page template overrides: pause, resume.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('pause')->defaultNull()->end()
                        ->scalarNode('resume')->defaultNull()->end()
                    ->end()
                ->end()
            ->end();

        return $node;
    }

    /**
     * Whether a processed profile sets `block_sign_in` without the account status check that applies it.
     *
     * @param array<string, mixed> $profile
     */
    public static function blockSignInWithoutChecker(array $profile): bool
    {
        /* @var array{account_pause?: array{enabled?: bool, block_sign_in?: bool}, account_status?: array{enabled?: bool}} $profile */
        return ($profile['account_pause']['enabled'] ?? false) === true
            && ($profile['account_pause']['block_sign_in'] ?? false) === true
            && ($profile['account_status']['enabled'] ?? true) !== true;
    }
}
