<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Tests\Unit\Pause\Fixtures;

use DateTimeImmutable;
use Nowo\UserKitBundle\Model\PausableAccountInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Plain pausable user of the unit tests (no Doctrine).
 */
final class PausableUser implements PausableAccountInterface, UserInterface
{
    public function __construct(
        public ?string $id = '1',
        public ?DateTimeImmutable $pausedAt = null,
        public ?DateTimeImmutable $pausedUntil = null,
    ) {
    }

    public function getPausedAt(): ?DateTimeImmutable
    {
        return $this->pausedAt;
    }

    public function getPausedUntil(): ?DateTimeImmutable
    {
        return $this->pausedUntil;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function eraseCredentials(): void
    {
    }

    public function getUserIdentifier(): string
    {
        return 'user-' . $this->id;
    }
}
