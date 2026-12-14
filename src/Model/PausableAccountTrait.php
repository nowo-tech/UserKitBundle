<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Model;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Nowo\UserKitBundle\Pause\Utc;

/**
 * 1.25.0: Doctrine-mapped `paused_at` / `paused_until` columns implementing {@see PausableAccountInterface}.
 *
 * Both columns are nullable `datetime_immutable` (no default, no backfill: an online-safe `ALTER TABLE … ADD`). UserKit
 * writes them with conditional DQL `UPDATE`s by id (never by flushing the application's unit of work) and stores UTC
 * wall-clock values; the getters read them back as UTC whatever the PHP default time zone is.
 */
trait PausableAccountTrait
{
    #[ORM\Column(name: 'paused_at', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $pausedAt = null;

    #[ORM\Column(name: 'paused_until', type: 'datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $pausedUntil = null;

    /**
     * When the current (or last, not yet cleared) pause started (UTC), or null.
     */
    public function getPausedAt(): ?DateTimeImmutable
    {
        return Utc::wallClock($this->pausedAt);
    }

    /**
     * When the current (or last, not yet cleared) pause ends (UTC), or null.
     */
    public function getPausedUntil(): ?DateTimeImmutable
    {
        return Utc::wallClock($this->pausedUntil);
    }

    /**
     * Forgets the pause (GDPR erasure; the erasure unit flushes it).
     */
    public function clearAccountPause(): void
    {
        // @igor-ignore - Domain model value object; instance-scoped, not a shared service.
        $this->pausedAt    = null;
        $this->pausedUntil = null;
    }
}
