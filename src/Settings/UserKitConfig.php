<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Settings;

use function is_int;
use function max;
use function min;

/**
 * Effective runtime settings of the bundle (1.26, REQ-RUNTIME-004). Immutable; validates every value it gets, so a
 * provider is never trusted.
 *
 * - `onlineThreshold`: an override of `last_activity.online_threshold` of every profile, clamped to
 *   {@see self::MIN_ONLINE_THRESHOLD}..{@see self::MAX_ONLINE_THRESHOLD} seconds. Null (also for a value that is not an
 *   integer) means "no override": the threshold of the profile configuration applies.
 */
final readonly class UserKitConfig
{
    public const MIN_ONLINE_THRESHOLD = 1;

    /** One day: a user not seen for longer is not "online" in any sense a page can show. */
    public const MAX_ONLINE_THRESHOLD = 86_400;

    /** Seconds within which a user counts as online, replacing the profile configuration; null = no override. */
    public ?int $onlineThreshold;

    /**
     * @param mixed $onlineThreshold `online_threshold`
     */
    public function __construct(mixed $onlineThreshold = null)
    {
        $this->onlineThreshold = is_int($onlineThreshold)
            ? max(self::MIN_ONLINE_THRESHOLD, min(self::MAX_ONLINE_THRESHOLD, $onlineThreshold))
            : null;
    }
}
