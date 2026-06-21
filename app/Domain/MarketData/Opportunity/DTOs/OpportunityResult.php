<?php

namespace App\Domain\MarketData\Opportunity\DTOs;

use App\Domain\MarketData\Enums\Timeframe;
use Carbon\CarbonImmutable;

/**
 * OE-1 · the engine's public output for an instrument. `primary` is the winning
 * opportunity, or null when none clears the floor / MSE can't classify — the honest
 * NoOpportunity result (never a fabricated setup). `others` is reserved for the future
 * Other Opportunities rail and is deliberately empty in OE-1 (Card 1 only).
 * `marketStateRef` records the MSE engine version this was built on (provenance).
 *
 * @param OpportunityReading[] $others
 */
final readonly class OpportunityResult
{
    public const VERSION = 'oe-1';

    /** @param array<int, OpportunityReading> $others */
    public function __construct(
        public string $instrument,
        public CarbonImmutable $asOf,
        public Timeframe $timeframe,
        public ?OpportunityReading $primary,
        public array $others,
        public string $marketStateRef,   // MarketStateResult::VERSION it was built on
        public ?string $reason,          // set when primary is null (MSE_UNKNOWN / WARMUP / NO_SETUP)
        public string $engineVersion,
    ) {}

    public function hasOpportunity(): bool
    {
        return $this->primary !== null;
    }

    /** Honest "no tradeable setup here" result — never a fabricated opportunity. */
    public static function noOpportunity(
        string $instrument,
        CarbonImmutable $asOf,
        Timeframe $timeframe,
        string $reason,
        string $marketStateRef,
    ): self {
        return new self(
            instrument: $instrument,
            asOf: $asOf,
            timeframe: $timeframe,
            primary: null,
            others: [],
            marketStateRef: $marketStateRef,
            reason: $reason,
            engineVersion: self::VERSION,
        );
    }
}
