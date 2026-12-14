<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Model;

use DateTimeImmutable;
use Nowo\UserKitBundle\Pause\AccountPauseStatus;
use Nowo\UserKitBundle\Pause\AccountPauseStoreInterface;

/**
 * 1.25.0: contract of user entities whose owner can pause the account for a while (`account_pause` of the profile).
 *
 * Both instants are UTC. The pause is active while `now < getPausedUntil()`; it ends on its own at that instant (no
 * write is needed, see {@see AccountPauseStatus::at()}). Use {@see PausableAccountTrait} for
 * the two Doctrine columns, or implement the getters on a model whose columns are written by a host
 * {@see AccountPauseStoreInterface}.
 */
interface PausableAccountInterface
{
    /**
     * When the current (or last, not yet cleared) pause started, or null.
     */
    public function getPausedAt(): ?DateTimeImmutable;

    /**
     * When the current (or last, not yet cleared) pause ends, or null when the account is not paused.
     */
    public function getPausedUntil(): ?DateTimeImmutable;
}
