<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

use function array_map;
use function array_values;

/**
 * 1.25.0: the processed `profiles.<name>.account_pause` node of one profile (immutable).
 */
final readonly class AccountPauseSettings
{
    /** Route of the bundle's resume page (the default `redirect_route`). */
    public const DEFAULT_REDIRECT_ROUTE = 'nowo_user_kit_account_pause_resume';

    /**
     * @param list<int> $durations
     * @param list<string> $allowedRoutes
     * @param list<string> $apiPathPrefixes
     */
    public function __construct(
        public bool $enabled = false,
        public array $durations = [7, 30, 90],
        public array $allowedRoutes = [],
        public string $redirectRoute = self::DEFAULT_REDIRECT_ROUTE,
        public array $apiPathPrefixes = ['/api/'],
        public bool $blockSignIn = false,
        public bool $lazyEnd = true,
    ) {
    }

    /**
     * @param array<string, mixed> $config processed `account_pause` node
     */
    public static function fromConfig(array $config): self
    {
        /* @var array{enabled: bool, durations: list<int>, allowed_routes: list<string>, redirect_route: string, api_path_prefixes: list<string>, block_sign_in: bool, lazy_end: bool} $config */
        return new self(
            enabled: $config['enabled'],
            durations: array_values(array_map(intval(...), $config['durations'])),
            allowedRoutes: array_values($config['allowed_routes']),
            redirectRoute: $config['redirect_route'],
            apiPathPrefixes: array_values($config['api_path_prefixes']),
            blockSignIn: $config['block_sign_in'],
            lazyEnd: $config['lazy_end'],
        );
    }
}
