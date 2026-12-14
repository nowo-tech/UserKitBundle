<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\PersonalData;

use Nowo\UserKitBundle\Pause\AccountPauseManagerInterface;
use Nowo\UserKitBundle\Pause\Event\AccountPauseEndedEvent;
use Nowo\UserKitBundle\Pause\Event\AccountResumedEvent;
use Nowo\UserKitBundle\PersonalData\ErasureRequest;
use Nowo\UserKitBundle\PersonalData\PersonalDataEraserInterface;

use function is_callable;

/**
 * 1.25.0: clears the pause of users exposing `clearAccountPause()` (provided by `PausableAccountTrait`): an erasure is
 * allowed while the account is paused and ends the pause, reported like an early end by the owner: a running pause is
 * resumed through the manager first, so {@see AccountResumedEvent} is dispatched (no actor id; audit QUA-v-2). A pause
 * that had ended on its own without being cleared gets its {@see AccountPauseEndedEvent} instead (audit QUA-10).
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
        if ($this->pauses?->status($request->user)->isPaused() === true) {
            $this->pauses->resume($request->user);
        } else {
            $this->pauses?->endIfExpired($request->user);
        }
        $clear = [$request->user, 'clearAccountPause'];
        if (is_callable($clear)) {
            $clear();
        }
    }
}
