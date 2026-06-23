<?php

namespace App\Domain\MarketData\Opportunity\Catalog;

use App\Domain\MarketData\DTOs\StateEvidence;
use App\Domain\MarketData\Opportunity\Enums\OpportunityDirection;

/**
 * OE-1 · the internal output of a setup's assessor — the per-tick computation a
 * catalog entry produces from the current MSE result + features. Not a public engine
 * DTO: it is the raw material the detector ranks and the engine folds into an
 * OpportunityReading. `fit` is the setup's intrinsic 0..1 match; evidence + thesis are
 * factual, vocab-guarded strings (no advice, no prediction).
 *
 * @param StateEvidence[] $evidence
 */
final readonly class OpportunityAssessment
{
    /** @param array<int, StateEvidence> $evidence */
    public function __construct(
        public float $fit,
        public OpportunityDirection $direction,
        public string $thesis,
        public array $evidence,
    ) {}
}
