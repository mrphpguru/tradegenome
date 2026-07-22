<?php

namespace App\Domain\Analyst\Evidence\Observations;

use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;
use App\Domain\Analyst\Evidence\ValueObjects\ReadingSignature;

/**
 * Which strikes sit between spot and the candidate, and how much OI is at each. Reports where
 * capital sits — never whether that constitutes resistance, and never that a wall will hold.
 */
final class StructureObservation extends EvidenceObservation
{
    public function __construct(
        ObservationState $state,
        Provenance $provenance,
        /** @var list<array{strike: float, oi: int, isHeaviest: bool}> nearest first */
        public readonly array $walls = [],
        public readonly ?string $side = null,     // call | put
        public readonly ?string $unknownReason = null,
    ) {
        parent::__construct($state, $provenance);
    }

    public function kind(): ObservationKind
    {
        return ObservationKind::Structure;
    }

    public function facts(): array
    {
        return ['walls' => $this->walls, 'side' => $this->side, 'unknownReason' => $this->unknownReason];
    }

    public function statement(): string
    {
        if ($this->state === ObservationState::Unknown) {
            return 'Not known — '.($this->unknownReason ?? 'no chain captured for this window');
        }

        $side = $this->side ?? 'option';
        $count = count($this->walls);

        if ($count === 0) {
            return sprintf('No %s walls between spot and strike', $side);
        }

        $named = array_map(function (array $w) {
            $label = number_format($w['strike']);

            return ($w['isHeaviest'] ?? false) ? $label.' (heaviest on the board)' : $label;
        }, $this->walls);

        return sprintf('%d %s wall%s between spot and strike: %s', $count, $side, $count === 1 ? '' : 's', implode(', ', $named));
    }

    /** V1: how many walls stand in the way, and which one is nearest. */
    public function signature(): ReadingSignature
    {
        if ($this->state === ObservationState::Unknown) {
            return ReadingSignature::unknown();
        }

        $nearest = $this->walls[0]['strike'] ?? null;

        return new ReadingSignature($this->state, [
            'count' => min(count($this->walls), 4),
            'nearest' => $nearest !== null ? (string) $nearest : 'none',
        ]);
    }

    public static function fromFacts(ObservationState $state, array $facts, Provenance $provenance): self
    {
        return new self($state, $provenance, $facts['walls'] ?? [], $facts['side'] ?? null, $facts['unknownReason'] ?? null);
    }
}
