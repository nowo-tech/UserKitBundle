<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

/**
 * 1.25.0: state of an account pause at a given instant ({@see AccountPauseStatus::at()}).
 */
enum AccountPauseState: string
{
    /** Not paused (no pause, or the pause columns were cleared). */
    case Active = 'active';

    /** Paused: `now < pausedUntil`. */
    case Paused = 'paused';

    /** The pause ended on its own (`now >= pausedUntil`) and its columns are not cleared yet: the account is active. */
    case Ended = 'ended';
}
