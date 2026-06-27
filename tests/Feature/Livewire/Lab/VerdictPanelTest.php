<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\Validation\DTOs\CapitalPlan;
use App\Domain\Validation\DTOs\FailureCriteria;
use App\Domain\Validation\DTOs\RegimeExpectation;
use App\Domain\Validation\DTOs\StrategyThesisData;
use App\Domain\Validation\DTOs\ThesisExpectations;
use App\Domain\Validation\Enums\CapitalPlanMode;
use App\Domain\Validation\Enums\EdgeThesis;
use App\Domain\Validation\Enums\HoldingExpectation;
use App\Domain\Validation\Enums\PredictedFailure;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Enums\ThesisIntent;
use App\Domain\Validation\Enums\TradeFrequency;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Models\StrategyThesis;
use App\Livewire\Lab\VerdictPanel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class VerdictPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_renders_the_graded_verdict_when_thesis_and_evidence_exist(): void
    {
        $this->seedCloses([10, 10, 15, 30, 31, 20, 19]); // ≥1 completed trade
        $strategy = $this->strategy();
        $this->thesis($strategy);

        Livewire::test(VerdictPanel::class, ['strategy' => $strategy])
            ->assertSee('Overall')
            ->assertSee('backtest trades')
            ->assertSee('Win rate')         // expectation row rendered
            ->assertDontSee('No Strategy Thesis to grade');
    }

    public function test_shows_empty_state_without_a_thesis(): void
    {
        $this->seedCloses([10, 10, 15, 30, 31, 20, 19]);
        $strategy = $this->strategy(); // no thesis recorded

        Livewire::test(VerdictPanel::class, ['strategy' => $strategy])
            ->assertSee('No Strategy Thesis to grade')
            ->assertDontSee('Overall');
    }

    public function test_shows_no_evidence_state_without_candles(): void
    {
        $strategy = $this->strategy();
        $this->thesis($strategy);

        Livewire::test(VerdictPanel::class, ['strategy' => $strategy])
            ->assertSee('no backtest evidence');
    }

    private function seedCloses(array $closes): void
    {
        $ts = CarbonImmutable::parse('2026-05-14 09:15:00');
        foreach ($closes as $c) {
            MarketCandle::create([
                'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
                'granularity' => 'm1', 'contract_expiry' => '',
                'ts' => $ts, 'open' => $c, 'high' => $c, 'low' => $c, 'close' => $c, 'volume' => 1000,
            ]);
            $ts = $ts->addMinute();
        }
    }

    private function strategy(): StrategyDefinition
    {
        return StrategyDefinition::create([
            'name' => 'EMA2', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'ruleset' => [
                'indicators' => ['ema2' => ['fn' => 'ema', 'input' => 'close', 'period' => 2]],
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema2']]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema2']]]],
            ],
        ]);
    }

    private function thesis(StrategyDefinition $strategy): void
    {
        StrategyThesis::record($strategy, User::factory()->create(), new StrategyThesisData(
            intent: ThesisIntent::OwnIdea,
            edgeThesis: EdgeThesis::TrendPersistence,
            frequency: TradeFrequency::Intraday,
            holding: HoldingExpectation::Minutes,
            regime: new RegimeExpectation(works: [Regime::TrendingUp]),
            failureCriteria: new FailureCriteria(maxDrawdownPct: 20, beatFd: true),
            capitalPlan: new CapitalPlan(CapitalPlanMode::FixedAmount, 100000),
            confidence: 6,
            predictedFailure: PredictedFailure::TrendDisappeared,
            expectations: new ThesisExpectations(winRatePct: 55, profitFactor: 1.3),
        ));
    }
}
