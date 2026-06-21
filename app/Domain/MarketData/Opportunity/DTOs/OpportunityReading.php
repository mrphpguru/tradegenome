<?php

namespace App\Domain\MarketData\Opportunity\DTOs;

use App\Domain\MarketData\DTOs\StateEvidence;
use App\Domain\MarketData\Opportunity\Enums\OpportunityDirection;
use App\Domain\MarketData\Opportunity\Enums\OpportunityStage;
use Carbon\CarbonImmutable;

/**
 * OE-1 · one opportunity's verdict — everything the Current Opportunity card's
 * OE-owned fields read. `pattern`/`name` are identity, `stage`/`stageProgress` drive
 * the lifecycle bar, `evidence` the factual "why" bullets, `reliability` the personal
 * record, `thesis` the ≤2-line factual summary. System language only;
 * OpportunityPresenter is the single translator to the card.
 *
 * @param StateEvidence[] $evidence
 */
final readonly class OpportunityReading
{
    /** @param array<int, StateEvidence> $evidence */
    public function __construct(
        public string $pattern,               // → Card "Pattern" (catalog key)
        public string $name,                  // → Card "Opportunity Name" (display label)
        public OpportunityDirection $direction,
        public OpportunityStage $stage,       // → lifecycle bar
        public float $stageProgress,          // 0..1 within the current stage
        public CarbonImmutable $stageSince,
        public float $fit,                    // setup intrinsic match 0..1
        public float $score,                  // composed opportunity score 0..1
        public float $displayStrength,        // round(score×10, 1) → the "/10"
        public string $thesis,                // → Opportunity Thesis (≤2 lines, factual)
        public array $evidence,               // → Evidence bullets
        public OpportunityReliability $reliability,
    ) {}
}
