<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Exception;

use LogicException;
use Nowo\UserKitBundle\Model\PausableAccountInterface;

/**
 * 1.25.0: the account cannot be paused: its profile does not enable `account_pause`, the user does not implement
 * {@see PausableAccountInterface}, it has no identifier, or (Q-UP-8: pause is self-service only)
 * another user asked for it.
 */
final class AccountPauseUnavailableException extends LogicException
{
}
