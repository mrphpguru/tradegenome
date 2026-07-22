<?php

namespace App\Domain\Analyst\Evidence\Observations;

use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;
use App\Domain\Analyst\Evidence\ValueObjects\ReadingSignature;

/**
 * Whether OI at the nearest intervening strike is being added to or reduced. Reports the change and
 * its direction; never names who is writing, and never claims the flow is fresh writing rather than
 * long buildup — separating those requires the premium-against-the-underlying test that is
 * deliberately deferred (see project docs on the migration v2 slice). Until then, "added" and
 * "reduced" are the honest words.
 */
final class DefendersObservation extends EvidenceObservation
{
    /** Below this the OI change is not distinguishable from noise, so direction is stated unclear. */
    public const MIN_CHANGE_PCT = 2.0;

    public function __construct(
        ObservationState $state,
        Provenance $provenance,
        public readonly ?float $strike = null,
        public readonly ?float $changePct = null,
        public readonly ?int $oiNow = null,
        public readonly ?string $direction = null,   // adding | reducing | unclear
        public readonly ?string $sinceLabel = null,
        public readonly ?string $unknownReason = null,
    ) {
        parent::__construct($state, $provenance);
    }

    public function kind(): ObservationKind
    {
        return ObservationKind::Defenders;
    }

    public function facts(): array
    {
        return [
            'strike' => $this->strike,
            'changePct' => $this->changePct,
            'oiNow' => $this->oiNow,
            'direction' => $this->direction,
            'sinceLabel' => $this->sinceLabel,
            'unknownReason' => $this->unknownReason,
        ];
    }

    public function statement(): string
    {
        if ($this->state === ObservationState::Unknown) {
            return 'Not known — '.($this->unknownReason ?? 'no wall between spot and strike to watch');
        }

        $magnitude = sprintf('OI at %s %s %s%%', number_format((float) $this->strike),
            $this->changePct >= 0 ? 'up' : 'down', number_format(abs((float) $this->changePct), 0));

        $since = $this->sinceLabel !== null ? ' since '.$this->sinceLabel : '';

        $tail = match ($this->direction) {
            'adding' => ' — still being added to',
            'reducing' => ' — being reduced',
            default => ' — direction unclear',
        };

        return $magnitude.$since.$tail;
    }

    /** V1: the direction at the nearest intervening strike. Three states, nothing finer. */
    public function signature(): ReadingSignature
    {
        if ($this->state === ObservationState::Unknown) {
            return ReadingSignature::unknown();
        }

        return new ReadingSignature($this->state, [
            'direction' => $this->direction ?? 'unclear',
            'strike' => $this->strike !== null ? (string) $this->strike : 'none',
        ]);
    }

    public static function fromFacts(ObservationState $state, array $facts, Provenance $provenance): self
    {
        return new self($state, $provenance, $facts['strike'] ?? null, $facts['changePct'] ?? null, $facts['oiNow'] ?? null, $facts['direction'] ?? null, $facts['sinceLabel'] ?? null, $facts['unknownReason'] ?? null);
    }
}
