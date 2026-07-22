<?php

namespace App\Domain\Analyst\Evidence\DTOs;

use App\Domain\Analyst\Evidence\Enums\ObservationKind;

/**
 * Which observation signatures read differently between two snapshots.
 *
 * INTERNAL. The magnitude exists ONLY to order competing invitations. It must never reach the card
 * — the product law is that an invitation states the staleness and never the change. ReReadInvitation
 * deliberately cannot carry one of these.
 */
final readonly class SnapshotDelta
{
    /** @param list<ObservationKind> $changed */
    public function __construct(
        public array $changed,
        public int $magnitude,
    ) {}

    public static function none(): self
    {
        return new self([], 0);
    }

    public function isMaterial(): bool
    {
        return $this->changed !== [];
    }
}
