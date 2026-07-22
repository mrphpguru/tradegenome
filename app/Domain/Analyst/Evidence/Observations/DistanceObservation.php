<?php

namespace App\Domain\Analyst\Evidence\Observations;

use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;
use App\Domain\Analyst\Evidence\ValueObjects\ReadingSignature;

/**
 * How far the strike is, against how much this market has actually moved today. A raw point count
 * is not evidence until the trader can read it without doing the division himself.
 */
final class DistanceObservation extends EvidenceObservation
{
    public function __construct(
        ObservationState $state,
        Provenance $provenance,
        public readonly ?float $points = null,
        public readonly ?float $todayRange = null,
        public readonly ?float $ratio = null,
        public readonly ?string $unknownReason = null,
    ) {
        parent::__construct($state, $provenance);
    }

    public function kind(): ObservationKind
    {
        return ObservationKind::Distance;
    }

    public function facts(): array
    {
        return [
            'points' => $this->points,
            'todayRange' => $this->todayRange,
            'ratio' => $this->ratio,
            'unknownReason' => $this->unknownReason,
        ];
    }

    public function statement(): string
    {
        if ($this->state === ObservationState::Unknown) {
            return 'Not known — '.($this->unknownReason ?? 'no spot reference captured');
        }

        $pts = number_format((float) $this->points).' pts away';

        if ($this->ratio === null) {
            return $pts.' — today\'s range not yet measurable';
        }

        $comparison = sprintf('%s — %s× everything this market has moved today', $pts, number_format($this->ratio, 1));

        // The yardstick is only as good as the capture behind it: a thin session understates the
        // range and so overstates the multiple. Say so rather than letting it pass as a full read.
        if ($this->state === ObservationState::Partial) {
            return $comparison.sprintf(' (measured from %d%% of the session)', (int) round($this->provenance->completeness->ratio() * 100));
        }

        return $comparison;
    }

    /** V1: the band the distance occupies relative to today's range. Coarse on purpose. */
    public function signature(): ReadingSignature
    {
        if ($this->state === ObservationState::Unknown || $this->ratio === null) {
            return ReadingSignature::unknown();
        }

        $band = match (true) {
            $this->ratio < 0.5 => 'inside-today',
            $this->ratio < 1.0 => 'under-today',
            $this->ratio < 1.5 => 'about-today',
            $this->ratio < 2.5 => 'over-today',
            default => 'far-over-today',
        };

        return new ReadingSignature($this->state, ['band' => $band]);
    }

    public static function fromFacts(ObservationState $state, array $facts, Provenance $provenance): self
    {
        return new self($state, $provenance, $facts['points'] ?? null, $facts['todayRange'] ?? null, $facts['ratio'] ?? null, $facts['unknownReason'] ?? null);
    }
}
