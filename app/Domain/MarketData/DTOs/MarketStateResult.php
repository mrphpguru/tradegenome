<?php

namespace App\Domain\MarketData\DTOs;

use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Enums\StateConfidenceTier;
use App\Domain\MarketData\Enums\StateDirection;
use App\Domain\MarketData\Enums\Timeframe;
use Carbon\CarbonImmutable;

/**
 * MSE-1A · the engine's public output. System language only (enum tokens) —
 * MarketStatePresenter turns it into trader copy. Carries the committed primary
 * state, plus the in-progress transition (pendingState/transitionProgress) and the
 * prior committed state — exactly what the four cockpit cards read (MSE-1A §6).
 */
final readonly class MarketStateResult
{
    public function __construct(
        public string $instrument,
        public CarbonImmutable $asOf,
        public Timeframe $timeframe,
        public MarketStateReading $primary,
        public ?MarketState $pendingState,
        public float $transitionProgress,   // 0..1 toward pendingState
        public ?MarketState $previousState,
        public ?CarbonImmutable $stateSince,
        public ?string $reason,             // set when primary is Unknown (WARMUP/STALE_DATA/NO_PRICE_DATA)
        public string $engineVersion,
    ) {}

    public const VERSION = 'mse-1a';

    /** Honest "can't classify" result — never a fabricated state. */
    public static function unknown(
        string $instrument,
        CarbonImmutable $asOf,
        Timeframe $timeframe,
        string $reason,
    ): self {
        return new self(
            $instrument,
            $asOf,
            $timeframe,
            new MarketStateReading(
                MarketState::Unknown,
                StateDirection::None,
                0.0,
                0.0,
                0.0,
                StateConfidenceTier::Insufficient,
                [],
            ),
            null,
            0.0,
            null,
            null,
            $reason,
            self::VERSION,
        );
    }
}
