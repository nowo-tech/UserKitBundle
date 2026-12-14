<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Attribute;

use Attribute;

/**
 * 1.25.0: a controller (class or method) a paused account may still reach (account deletion, data export, legal
 * pages…). Read by the account pause request gate from the matched `_controller`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final class AllowedWhilePaused
{
}
