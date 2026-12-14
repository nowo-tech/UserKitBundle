<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Security;

use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

/**
 * 1.25.0: sign-in refused because the account is paused, only with `account_pause.block_sign_in: true` (off by default:
 * a paused owner signs in to resume or delete the account). Message key `account_pause.sign_in_blocked`.
 */
final class AccountPausedAuthException extends CustomUserMessageAccountStatusException
{
    public const MESSAGE_KEY = 'account_pause.sign_in_blocked';

    public function __construct()
    {
        parent::__construct(self::MESSAGE_KEY);
    }
}
