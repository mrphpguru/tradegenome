<?php

namespace App\Domain\Analyst\Evidence\Card;

use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Observations\EvidenceObservation;

/**
 * The card's arrangement of one observation. Presentation concerns that belong to the card and
 * nowhere else — its label and its position — live here, which is why renaming a card label touches
 * no observation, no signature and no comparison.
 *
 * Lines exist only inside the card. Replay, Backtest, AI Coach and Journal consume observations.
 */
final readonly class EvidenceLine
{
    public function __construct(
        public ObservationKind $kind,
        public EvidenceObservation $observation,
        public string $label,
        public int $position,
    ) {}

    public function statement(): string
    {
        return $this->observation->statement();
    }

    public function isKnown(): bool
    {
        return $this->observation->isKnown();
    }
}
