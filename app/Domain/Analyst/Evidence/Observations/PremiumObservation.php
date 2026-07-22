<?php

namespace App\Domain\Analyst\Evidence\Observations;

use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;
use App\Domain\Analyst\Evidence\ValueObjects\ReadingSignature;

/**
 * What the market is paying for this strike now, and what it was paying earlier. The market pricing
 * the exact question the card asks, in the market's own units — no model, no inference. Never says
 * a premium is cheap, rich, or collapsing toward anything.
 */
final class PremiumObservation extends EvidenceObservation
{
    public function __construct(
        ObservationState $state,
        Provenance $provenance,
        public readonly ?float $now = null,
        public readonly ?float $then = null,
        public readonly ?string $sinceLabel = null,
        public readonly ?string $unknownReason = null,
    ) {
        parent::__construct($state, $provenance);
    }

    public function kind(): ObservationKind
    {
        return ObservationKind::Premium;
    }

    public function facts(): array
    {
        return ['now' => $this->now, 'then' => $this->then, 'sinceLabel' => $this->sinceLabel, 'unknownReason' => $this->unknownReason];
    }

    public function statement(): string
    {
        if ($this->state === ObservationState::Unknown) {
            return 'Not known — '.($this->unknownReason ?? 'no premium captured for this strike');
        }

        $now = '₹'.number_format((float) $this->now, 2);

        if ($this->then === null) {
            return $now.' — no earlier price captured in this window';
        }

        return sprintf('₹%s → %s%s', number_format($this->then, 2), $now,
            $this->sinceLabel !== null ? ' since '.$this->sinceLabel : '');
    }

    /** V1: bucketed premium level plus the direction of travel over the window. */
    public function signature(): ReadingSignature
    {
        if ($this->state === ObservationState::Unknown || $this->now === null) {
            return ReadingSignature::unknown();
        }

        $level = match (true) {
            $this->now < 2 => 'near-zero',
            $this->now < 5 => 'under-5',
            $this->now < 15 => '5-15',
            $this->now < 40 => '15-40',
            default => 'over-40',
        };

        $direction = 'unchanged';
        if ($this->then !== null && $this->then > 0) {
            $move = ($this->now - $this->then) / $this->then;
            $direction = match (true) {
                $move <= -0.20 => 'decaying',
                $move >= 0.20 => 'rising',
                default => 'holding',
            };
        }

        return new ReadingSignature($this->state, ['level' => $level, 'direction' => $direction]);
    }

    public static function fromFacts(ObservationState $state, array $facts, Provenance $provenance): self
    {
        return new self($state, $provenance, $facts['now'] ?? null, $facts['then'] ?? null, $facts['sinceLabel'] ?? null, $facts['unknownReason'] ?? null);
    }
}
