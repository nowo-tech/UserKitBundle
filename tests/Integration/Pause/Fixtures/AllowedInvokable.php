<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Integration\Pause\Fixtures;

use Nowo\UserKitBundle\Attribute\AllowedWhilePaused;
use Symfony\Component\HttpFoundation\Response;

/**
 * An invokable controller allowed while paused (class attribute).
 */
#[AllowedWhilePaused]
final class AllowedInvokable
{
    public function __invoke(): Response
    {
        return new Response('invokable');
    }
}
