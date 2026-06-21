<?php

namespace App\Domain\MarketData\Opportunity\DTOs;

use App\Domain\MarketData\DTOs\MarketFeatures;
use App\Domain\MarketData\DTOs\MarketStateResult;
use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Opportunity\Catalog\OpportunityAssessment;
use Closure;

/**
 * OE-1 · one catalog entry — a state-gated, price-structure setup definition (the OE
 * analogue of MarketData\Patterns\PatternDefinition). Each setup is data, not an
 * engine branch: it declares which MSE states it can exist in and a single pure
 * `assessor` that, given the current MSE result + feature vector, returns its fit,
 * direction, factual thesis and evidence. Adding a fifth opportunity is a catalog
 * entry, not an engine change.
 *
 * @phpstan-type Assessor Closure(MarketStateResult, MarketFeatures): OpportunityAssessment
 */
final readonly class OpportunitySetup
{
    /**
     * @param array<int, MarketState> $validStates
     * @param Closure(MarketStateResult, MarketFeatures): OpportunityAssessment $assessor
     */
    public function __construct(
        public string $key,          // canonical Pattern token, e.g. 'pullback_continuation'
        public string $displayName,  // Opportunity Name, e.g. 'Pullback Continuation'
        public array $validStates,
        public Closure $assessor,
    ) {}

    public function appliesTo(MarketState $state): bool
    {
        return in_array($state, $this->validStates, true);
    }

    public function assess(MarketStateResult $result, MarketFeatures $features): OpportunityAssessment
    {
        return ($this->assessor)($result, $features);
    }
}
