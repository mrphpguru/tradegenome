<?php

namespace App\Domain\Analyst\Evidence\Observations;

use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;
use App\Domain\Analyst\Evidence\ValueObjects\ReadingSignature;

/**
 * The unit of the platform. The market produces observations; the card arranges them into lines.
 * Immutable and self-describing: handed to a consumer with no database access, an observation still
 * explains itself completely.
 *
 * Replay, Backtest, AI Coach and Journal consume observations directly and never encounter a line.
 *
 * The statement is generated here, in the domain, because phrasing is a domain rule (the vocabulary
 * law) and not a presentation choice. The UI renders it verbatim.
 */
abstract class EvidenceObservation
{
    public function __construct(
        public readonly ObservationState $state,
        public readonly Provenance $provenance,
    ) {}

    abstract public function kind(): ObservationKind;

    /** The structured values behind the statement. */
    abstract public function facts(): array;

    /** The canonical sentence. Never contains a verdict, a forecast, or a judgement. */
    abstract public function statement(): string;

    /** Pure over $this->facts(). Never reads the warehouse. See EVIDENCE_PLATFORM.md §9. */
    abstract public function signature(): ReadingSignature;

    public function isKnown(): bool
    {
        return $this->state === ObservationState::Known;
    }

    public function toArray(): array
    {
        return [
            'kind' => $this->kind()->value,
            'state' => $this->state->value,
            'statement' => $this->statement(),
            'facts' => $this->facts(),
            'provenance' => $this->provenance->toArray(),
            'signature' => $this->signature()->toArray(),
        ];
    }

    /** @return class-string<self> */
    public static function classFor(ObservationKind $kind): string
    {
        return match ($kind) {
            ObservationKind::Distance => DistanceObservation::class,
            ObservationKind::Time => TimeObservation::class,
            ObservationKind::Structure => StructureObservation::class,
            ObservationKind::Defenders => DefendersObservation::class,
            ObservationKind::Premium => PremiumObservation::class,
            ObservationKind::TodaysBehaviour => TodaysBehaviourObservation::class,
        };
    }

    /**
     * Rebuild a stored observation. Deliberately restores from facts — not from the stored
     * statement or signature — so that a re-signed observation yields the current signature
     * definition while the facts stay exactly as the trader saw them.
     */
    public static function restore(array $data): self
    {
        $class = self::classFor(ObservationKind::from($data['kind']));

        return $class::fromFacts(
            ObservationState::from($data['state']),
            $data['facts'] ?? [],
            Provenance::fromArray($data['provenance'] ?? []),
        );
    }

    abstract public static function fromFacts(ObservationState $state, array $facts, Provenance $provenance): self;
}
