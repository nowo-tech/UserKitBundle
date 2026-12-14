<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\Security;

use Nowo\UserKitBundle\Pause\AccountPauseManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

use function is_object;

/**
 * 1.25.0: attribute {@see self::ACCOUNT_ACTIVE} — granted when the account (the subject, else the signed-in user) is
 * not paused: `#[IsGranted('ACCOUNT_ACTIVE')]`, `is_granted('ACCOUNT_ACTIVE')`.
 *
 * @extends Voter<string, mixed>
 */
final class AccountPauseVoter extends Voter
{
    public const ACCOUNT_ACTIVE = 'ACCOUNT_ACTIVE';

    public function __construct(
        private readonly AccountPauseManagerInterface $pauses,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::ACCOUNT_ACTIVE && ($subject === null || is_object($subject));
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = is_object($subject) ? $subject : $token->getUser();
        if (!is_object($user)) {
            return false;
        }
        $paused = $this->pauses->status($user)->isPaused();
        if ($paused) {
            $vote?->addReason('The account is paused.');
        }

        return !$paused;
    }
}
