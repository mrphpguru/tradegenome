<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Validation\DTOs\CapitalPlan;
use App\Domain\Validation\DTOs\FailureCriteria;
use App\Domain\Validation\DTOs\RegimeExpectation;
use App\Domain\Validation\DTOs\StrategyThesisData;
use App\Domain\Validation\Enums\CapitalPlanMode;
use App\Domain\Validation\Enums\EdgeThesis;
use App\Domain\Validation\Enums\HoldingExpectation;
use App\Domain\Validation\Enums\PredictedFailure;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Enums\ThesisIntent;
use App\Domain\Validation\Enums\TradeFrequency;
use App\Domain\Validation\Exceptions\ThesisLockedException;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Models\StrategyThesis;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StrategyThesisTest extends TestCase
{
    use RefreshDatabase;

    private function strategy(): StrategyDefinition
    {
        return StrategyDefinition::create([
            'name' => 'EMA Triple Trend', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1',
            'created_by' => null, 'ruleset' => ['entry' => ['all' => []]],
        ]);
    }

    private function data(): StrategyThesisData
    {
        return new StrategyThesisData(
            intent: ThesisIntent::ValidateClaim,
            edgeThesis: EdgeThesis::TrendPersistence,
            frequency: TradeFrequency::Intraday,
            holding: HoldingExpectation::Hours,
            regime: new RegimeExpectation(
                works: [Regime::TrendingUp, Regime::TrendingDown],
                avoid: [Regime::RangeBound],
            ),
            failureCriteria: new FailureCriteria(maxDrawdownPct: 15, minWinRatePct: 40, minProfitFactor: 1.1, beatFd: true, maxForwardDeviationPct: 30),
            capitalPlan: new CapitalPlan(CapitalPlanMode::FixedAmount, amount: 100000),
            confidence: 7,
            predictedFailure: PredictedFailure::TrendDisappeared,
        );
    }

    public function test_persists_and_reads_back_every_field(): void
    {
        $thesis = StrategyThesis::record($this->strategy(), User::factory()->create(), $this->data());

        $fresh = StrategyThesis::find($thesis->id)->toData();

        $this->assertSame(ThesisIntent::ValidateClaim, $fresh->intent);
        $this->assertSame(EdgeThesis::TrendPersistence, $fresh->edgeThesis);
        $this->assertSame(TradeFrequency::Intraday, $fresh->frequency);
        $this->assertSame(HoldingExpectation::Hours, $fresh->holding);
        $this->assertSame([Regime::TrendingUp, Regime::TrendingDown], $fresh->regime->works);
        $this->assertSame([Regime::RangeBound], $fresh->regime->avoid);
        $this->assertSame(15.0, $fresh->failureCriteria->maxDrawdownPct);
        $this->assertTrue($fresh->failureCriteria->beatFd);
        $this->assertSame(CapitalPlanMode::FixedAmount, $fresh->capitalPlan->mode);
        $this->assertSame(100000.0, $fresh->capitalPlan->amount);
        $this->assertSame(7, $fresh->confidence);
        $this->assertSame(PredictedFailure::TrendDisappeared, $fresh->predictedFailure);
    }

    public function test_a_locked_thesis_cannot_be_edited(): void
    {
        $thesis = StrategyThesis::record($this->strategy(), User::factory()->create(), $this->data()); // locks by default
        $this->assertTrue($thesis->isLocked());

        $this->expectException(ThesisLockedException::class);
        $thesis->update(['confidence' => 1]);
    }

    public function test_a_locked_thesis_cannot_be_deleted_directly(): void
    {
        $thesis = StrategyThesis::record($this->strategy(), User::factory()->create(), $this->data());

        $this->expectException(ThesisLockedException::class);
        $thesis->delete();
    }

    public function test_an_unlocked_draft_thesis_is_editable_then_locks(): void
    {
        $thesis = StrategyThesis::record($this->strategy(), User::factory()->create(), $this->data(), lock: false);
        $this->assertFalse($thesis->isLocked());

        $thesis->update(['confidence' => 9]); // editable while a draft
        $this->assertSame(9, $thesis->fresh()->confidence);

        $thesis->lock();
        $this->assertTrue($thesis->fresh()->isLocked());
    }

    public function test_thesis_is_reachable_from_the_strategy_and_survives_a_ruleset_edit(): void
    {
        $strategy = $this->strategy();
        StrategyThesis::record($strategy, User::factory()->create(), $this->data());

        // editing the strategy must not touch the thesis
        $strategy->update(['ruleset' => ['entry' => ['any' => []]]]);

        $this->assertNotNull($strategy->fresh()->thesis);
        $this->assertSame(EdgeThesis::TrendPersistence, $strategy->fresh()->thesis->edge_thesis);
    }

    public function test_one_thesis_per_strategy(): void
    {
        $strategy = $this->strategy();
        $user = User::factory()->create();
        StrategyThesis::record($strategy, $user, $this->data());

        $this->expectException(\Illuminate\Database\QueryException::class);
        StrategyThesis::record($strategy, $user, $this->data()); // unique strategy_definition_id
    }
}
