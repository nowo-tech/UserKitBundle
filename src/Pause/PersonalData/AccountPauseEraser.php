<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\PersonalData;

use Nowo\UserKitBundle\Pause\AccountPauseManagerInterface;
use Nowo\UserKitBundle\Pause\Event\AccountPauseEndedEvent;
use Nowo\UserKitBundle\PersonalData\ErasureRequest;
use Nowo\UserKitBundle\PersonalData\PersonalDataEraserInterface;

use function is_callable;

/**
 * 1.25.0: clears the pause of users exposing `clearAccountPause()` (provided by `PausableAccountTrait`): an erasure is
 * allowed while the account is paused and ends the pause. A pause that had ended on its own without being cleared gets
 * its {@see AccountPauseEndedEvent} first (audit QUA-10).
 */
final readonly class AccountPauseEraser implements PersonalDataEraserInterface
{
    public function __construct(
        private ?AccountPauseManagerInterface $pauses = null,
    ) {
    }

    public function getKey(): string
    {
        return 'account_pause';
    }

    public function supports(object $user): bool
    {
        return is_callable([$user, 'clearAccountPause']);
    }

    public function erase(ErasureRequest $request): void
    {
        $this->pauses?->endIfExpired($request->user);
        $clear = [$request->user, 'clearAccountPause'];
        if (is_callable($clear)) {
            $clear();
        }
    }
}
