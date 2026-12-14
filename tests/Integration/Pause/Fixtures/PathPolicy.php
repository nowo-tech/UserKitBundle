<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Integration\Pause\Fixtures;

use Nowo\UserKitBundle\Pause\PausedRequest;
use Nowo\UserKitBundle\Pause\PausedRequestPolicyInterface;

/**
 * Host policy: `/page/policy-allowed` passes, `/page/export` is refused although its controller is allowed.
 */
final class PathPolicy implements PausedRequestPolicyInterface
{
    /** @var list<PausedRequest> */
    public array $asked = [];

    public function isAllowedWhilePaused(PausedRequest $request): ?bool
    {
        $this->asked[] = $request;

        return match ($request->path) {
            '/page/policy-allowed' => true,
            '/page/export'         => false,
            default                => null,
        };
    }
}
