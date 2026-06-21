<?php

namespace Tests\Feature\Domain\MarketData\Opportunity;

use App\Domain\MarketData\DTOs\StateEvidence;
use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Opportunity\DTOs\OpportunityReading;
use App\Domain\MarketData\Opportunity\DTOs\OpportunityReliability;
use App\Domain\MarketData\Opportunity\Enums\OpportunityDirection;
use App\Domain\MarketData\Opportunity\Enums\OpportunityStage;
use Carbon\CarbonImmutable;
use Tests\Support\MarketData\OpportunityTestHelpers;
use Tests\TestCase;

class OpportunityLifecycleTest extends TestCase
{
    use OpportunityTestHelpers;

    private function setup_(): \App\Domain\MarketData\Opportunity\DTOs\OpportunitySetup
    {
        return $this->catalog()->find('pullback_continuation'); // valid only in Trending
    }

    private function previous(OpportunityStage $stage, string $pattern = 'pullback_continuation'): OpportunityReading
    {
        return new OpportunityReading(
            pattern: $pattern,
            name: 'X',
            direction: OpportunityDirection::Bull,
            stage: $stage,
            stageProgress: 0.0,
            stageSince: CarbonImmutable::now(),
            fit: 0.5,
            score: 0.5,
            displayStrength: 5.0,
            thesis: 't',
            evidence: [new StateEvidence('e', 0.1)],
            reliability: OpportunityReliability::insufficient(0, 5),
        );
    }

    public function test_established_strong_trend_reads_as_active(): void
    {
        $state = $this->makeState(MarketState::Trending); // pending null, progress 0 → established

        $result = $this->lifecycle()->stageFor($this->setup_(), 0.90, $state, null);

        $this->assertSame(OpportunityStage::Active, $result->stage);
    }

    public function test_unsettled_regime_caps_a_fresh_candidate_at_confirmed(): void
    {
        // MSE still transitioning into the state → a brand-new candidate cannot be Active yet.
        $state = $this->makeState(MarketState::Trending, pending: MarketState::Trending, progress: 0.5);

        $result = $this->lifecycle()->stageFor($this->setup_(), 0.90, $state, null);

        $this->assertSame(OpportunityStage::Confirmed, $result->stage);
    }

    public function test_dwell_prevents_skipping_forming_to_active_in_one_tick(): void
    {
        $state = $this->makeState(MarketState::Trending);

        // A single strong tick from Forming advances only to Confirmed, never straight to Active.
        $result = $this->lifecycle()->stageFor($this->setup_(), 0.90, $state, $this->previous(OpportunityStage::Forming));

        $this->assertSame(OpportunityStage::Confirmed, $result->stage);
    }

    public function test_hysteresis_holds_active_through_a_small_dip(): void
    {
        $state = $this->makeState(MarketState::Trending);

        $result = $this->lifecycle()->stageFor($this->setup_(), 0.66, $state, $this->previous(OpportunityStage::Active));

        $this->assertSame(OpportunityStage::Active, $result->stage);
    }

    public function test_active_decays_to_expiring_then_invalidated(): void
    {
        $state = $this->makeState(MarketState::Trending);

        $expiring = $this->lifecycle()->stageFor($this->setup_(), 0.50, $state, $this->previous(OpportunityStage::Active));
        $this->assertSame(OpportunityStage::Expiring, $expiring->stage);

        $invalidated = $this->lifecycle()->stageFor($this->setup_(), 0.10, $state, $this->previous(OpportunityStage::Active));
        $this->assertSame(OpportunityStage::Invalidated, $invalidated->stage);
    }

    public function test_state_change_invalidates_the_opportunity(): void
    {
        // MSE is shifting toward RangeBound — a Trending-only setup cannot survive it.
        $state = $this->makeState(MarketState::Trending, pending: MarketState::RangeBound, progress: 0.8);

        $result = $this->lifecycle()->stageFor($this->setup_(), 0.90, $state, $this->previous(OpportunityStage::Active));

        $this->assertSame(OpportunityStage::Invalidated, $result->stage);
    }
}
