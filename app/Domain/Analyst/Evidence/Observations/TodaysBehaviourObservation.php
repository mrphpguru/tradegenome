<?php

namespace App\Domain\Analyst\Evidence\Observations;

use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;
use App\Domain\Analyst\Evidence\ValueObjects\ReadingSignature;

/**
 * Boundary breaks and wall changes counted this session. Countable facts only — never a trend-day /
 * range-day label, which would be an uncalibrated archetype claim.
 */
final class TodaysBehaviourObservation extends EvidenceObservation
{
    public function __construct(
        ObservationState $state,
        Provenance $provenance,
        public readonly int $breaks = 0,
        public readonly int $wallChanges = 0,
        public readonly ?string $unknownReason = null,
    ) {
        parent::__construct($state, $provenance);
    }

    public function kind(): ObservationKind
    {
        return ObservationKind::TodaysBehaviour;
    }

    public function facts(): array
    {
        return ['breaks' => $this->breaks, 'wallChanges' => $this->wallChanges, 'unknownReason' => $this->unknownReason];
    }

    public function statement(): string
    {
        if ($this->state === ObservationState::Unknown) {
            return 'Not known — '.($this->unknownReason ?? 'not enough of this session captured');
        }

        $first = $this->breaks === 0
            ? 'No boundary broken since open.'
            : sprintf('%d boundary break%s since open.', $this->breaks, $this->breaks === 1 ? '' : 's');

        $second = $this->wallChanges === 0
            ? 'Both walls held.'
            : sprintf('Walls changed %d time%s.', $this->wallChanges, $this->wallChanges === 1 ? '' : 's');

        return $first.' '.$second;
    }

    /** V1: coarsened break and wall-change counts. */
    public function signature(): ReadingSignature
    {
        if ($this->state === ObservationState::Unknown) {
            return ReadingSignature::unknown();
        }

        $coarse = fn (int $n): string => match (true) {
            $n === 0 => '0',
            $n === 1 => '1',
            $n <= 3 => '2-3',
            default => '4+',
        };

        return new ReadingSignature($this->state, [
            'breaks' => $coarse($this->breaks),
            'wallChanges' => $coarse($this->wallChanges),
        ]);
    }

    public static function fromFacts(ObservationState $state, array $facts, Provenance $provenance): self
    {
        return new self($state, $provenance, (int) ($facts['breaks'] ?? 0), (int) ($facts['wallChanges'] ?? 0), $facts['unknownReason'] ?? null);
    }
}
