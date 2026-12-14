<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Pause\PersonalData;

use DateTimeImmutable;
use Nowo\UserKitBundle\Model\PausableAccountInterface;
use Nowo\UserKitBundle\Pause\AccountPauseManagerInterface;
use Nowo\UserKitBundle\PersonalData\PersonalDataExportProviderInterface;

/**
 * 1.25.0: section `account_pause`: `{status, pausedAt, pausedUntil}` (UTC instants, null when not paused).
 */
final readonly class AccountPauseExportProvider implements PersonalDataExportProviderInterface
{
    public function __construct(
        private AccountPauseManagerInterface $pauses,
    ) {
    }

    public function getSectionKey(): string
    {
        return 'account_pause';
    }

    public function supports(object $user): bool
    {
        return $user instanceof PausableAccountInterface;
    }

    /**
     * @return array{status: string, pausedAt: DateTimeImmutable|null, pausedUntil: DateTimeImmutable|null}
     */
    public function export(object $user): array
    {
        $status = $this->pauses->status($user);

        return ['status' => $status->state->value, 'pausedAt' => $status->pausedAt, 'pausedUntil' => $status->pausedUntil];
    }
}
