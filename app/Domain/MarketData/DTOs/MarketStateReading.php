<?php

namespace App\Domain\MarketData\DTOs;

use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Enums\StateConfidenceTier;
use App\Domain\MarketData\Enums\StateDirection;

/**
 * MSE-1A · one state's verdict. Detectors produce these with a provisional
 * confidence (= fit); the engine recomposes the chosen primary's confidence
 * (fit · margin · persistence, MSE-1A §4) via withConfidence().
 *
 * @param StateEvidence[] $evidence
 */
final readonly class MarketStateReading
{
    public function __construct(
        public MarketState $state,
        public StateDirection $direction,
        public float $fit,                  // 0..1 raw detector fit
        public float $confidence,           // 0..1
        public float $displayScore,         // 0..10
        public StateConfidenceTier $tier,
        public array $evidence = [],
    ) {}

    /** A zero-fit reading for a detector that does not fire. */
    public static function empty(MarketState $state, StateDirection $direction = StateDirection::None): self
    {
        return new self($state, $direction, 0.0, 0.0, 0.0, StateConfidenceTier::Insufficient, []);
    }

    /** Detector helper: build a reading whose confidence is provisionally its own fit. */
    public static function fromFit(MarketState $state, StateDirection $direction, float $fit, array $evidence): self
    {
        $fit = max(0.0, min(1.0, $fit));

        return new self(
            $state,
            $direction,
            $fit,
            $fit,
            round($fit * 10, 1),
            StateConfidenceTier::fromConfidence($fit),
            $evidence,
        );
    }

    /** Engine helper: clone with the composed confidence + derived tier/displayScore. */
    public function withConfidence(float $confidence): self
    {
        $confidence = max(0.0, min(1.0, $confidence));

        return new self(
            $this->state,
            $this->direction,
            $this->fit,
            $confidence,
            round($confidence * 10, 1),
            StateConfidenceTier::fromConfidence($confidence),
            $this->evidence,
        );
    }
}
