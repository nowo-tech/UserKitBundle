<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Routing;

use Nowo\UserKitBundle\Pause\Controller\AccountPauseController;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Attribute\Route as RouteAttribute;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function is_string;
use function rtrim;

/**
 * 1.25.0: route loader `nowo_user_kit_account_pause` (REQ-SF-004 rule 7: the only way to expose the pause pages).
 * Mounts the `#[Route]` attributes of {@see AccountPauseController} under `account_pause_ui.path`; nothing is loaded
 * unless `account_pause_ui.enabled` is true and a profile enables `account_pause`.
 *
 * ```yaml
 * # config/routes/nowo_user_kit_account_pause.yaml
 * nowo_user_kit_account_pause:
 *     resource: .
 *     type: nowo_user_kit_account_pause
 * ```
 */
final class AccountPauseRouteLoader extends Loader
{
    public const TYPE = 'nowo_user_kit_account_pause';

    public function __construct(
        private readonly bool $enabled = false,
        private readonly string $path = '/account/pause',
        ?string $env = null,
    ) {
        parent::__construct($env);
    }

    /**
     * Builds the collection (stateless: safe to load more than once).
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $collection = new RouteCollection();
        if (!$this->enabled) {
            return $collection;
        }
        $prefix = rtrim($this->path, '/');
        foreach ((new ReflectionClass(AccountPauseController::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(RouteAttribute::class) as $attribute) {
                $declared = $attribute->newInstance();
                $path     = is_string($declared->path) ? $declared->path : '';
                $collection->add((string) $declared->name, new Route(
                    $prefix . $path,
                    ['_controller' => AccountPauseController::class . '::' . $method->getName()],
                    methods: $declared->methods,
                ));
            }
        }

        return $collection;
    }

    /**
     * Type `nowo_user_kit_account_pause`.
     */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }
}
