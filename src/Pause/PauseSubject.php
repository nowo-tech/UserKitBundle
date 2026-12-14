<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause;

use InvalidArgumentException;

/**
 * 1.25.0: the account a pause write is about: the UserKit profile and the user's identifier (as a string; compared
 * exactly by the store, never cast loosely).
 */
final readonly class PauseSubject
{
    public function __construct(
        public string $profile,
        public string $userId,
    ) {
        if ($profile === '' || $userId === '') {
            throw new InvalidArgumentException('A pause subject needs a profile and a user identifier.');
        }
    }
}
