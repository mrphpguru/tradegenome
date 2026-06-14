<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Validation\DTOs\CapitalPlan;
use App\Domain\Validation\DTOs\FailureCriteria;
use App\Domain\Validation\DTOs\RegimeExpectation;
use App\Domain\Validation\DTOs\StrategyThesisData;
use App\Domain\Validation\Enums\CapitalPlanMode;
use App\Domain\Validation\Enums\EdgeThesis;
use App\Domain\Validation\Enums\ForwardTestStatus;
use App\Domain\Validation\Enums\HoldingExpectation;
use App\Domain\Validation\Enums\PredictedFailure;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Enums\ThesisIntent;
use App\Domain\Validation\Enums\TradeFrequency;
use App\Domain\Validation\Models\ForwardTest;
use App\Domain\Validation\Models\ForwardTestSnapshot;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Models\StrategyThesis;
use App\Domain\Validation\Services\KillSwitchMonitor;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KillSwitchMonitorTest extends TestCase
{
    use RefreshDatabase;

    private function strategyWithThesis(?FailureCriteria $criteria): StrategyDefinition
    {
        $strategy = StrategyDefinition::create([
            'name' => 'S', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'ruleset' => ['entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 1]]]],
        ]);
        if ($criteria !== null) {
            StrategyThesis::record($strategy, User::factory()->create(), new StrategyThesisData(
                ThesisIntent::OwnIdea, EdgeThesis::TrendPersistence, TradeFrequency::Intraday, HoldingExpectation::Hours,
                new RegimeExpectation([Regime::TrendingUp]), $criteria,
                new CapitalPlan(CapitalPlanMode::FixedAmount, 100000), 7, PredictedFailure::TrendDisappeared,
            ));
        }

        return $strategy;
    }

    private function forwardTestWithSnapshot(StrategyDefinition $strategy, array $snap): ForwardTest
    {
        $test = ForwardTest::create([
            'user_id' => User::factory()->create()->id, 'strategy_definition_id' => $strategy->id,
            'instrument' => 'NIFTY', 'granularity' => 'm1', 'ruleset_snapshot' => $strategy->ruleset,
            'cost_model' => [], 'starting_capital' => 100000, 'baseline' => ['available' => false],
            'warmup_bars' => 0, 'status' => ForwardTestStatus::Active, 'deployed_at' => CarbonImmutable::parse('2026-05-14'),
        ]);
        ForwardTestSnapshot::create($snap + ['forward_test_id' => $test->id, 'as_of_date' => '2026-06-11']);

        return $test;
    }

    public function test_breach_fires_when_sample_is_sufficient(): void
    {
        $strategy = $this->strategyWithThesis(new FailureCriteria(maxDrawdownPct: 15, minWinRatePct: 40, beatFd: true));
        $test = $this->forwardTestWithSnapshot($strategy, [
            'trades_completed' => 30, 'net_max_drawdown_pct' => 25, 'win_rate_pct' => 35, 'net_return_pct' => -10,
        ]);

        $status = app(KillSwitchMonitor::class)->evaluate($test);

        $this->assertTrue($status->isMonitored());
        $this->assertTrue($status->sufficientSample);
        $this->assertTrue($status->anyBreached);
        $breached = collect($status->switches)->where('breached', true)->pluck('label');
        $this->assertContains('Max drawdown', $breached);     // 25% > 15%
        $this->assertContains('Min win rate', $breached);      // 35% < 40%
        $this->assertContains('Beat FD', $breached);           // −10% < ~0.5% hurdle
    }

    public function test_within_limits_is_all_clear(): void
    {
        $strategy = $this->strategyWithThesis(new FailureCriteria(maxDrawdownPct: 15, minWinRatePct: 40, beatFd: true));
        $test = $this->forwardTestWithSnapshot($strategy, [
            'trades_completed' => 30, 'net_max_drawdown_pct' => 5, 'win_rate_pct' => 60, 'net_return_pct' => 4,
        ]);

        $this->assertFalse(app(KillSwitchMonitor::class)->evaluate($test)->anyBreached);
    }

    public function test_insufficient_sample_does_not_fire(): void
    {
        $strategy = $this->strategyWithThesis(new FailureCriteria(maxDrawdownPct: 15));
        $test = $this->forwardTestWithSnapshot($strategy, ['trades_completed' => 3, 'net_max_drawdown_pct' => 25]);

        $status = app(KillSwitchMonitor::class)->evaluate($test);

        $this->assertFalse($status->sufficientSample);
        $this->assertFalse($status->anyBreached);              // breach value present but gated by sample
    }

    public function test_strategy_without_a_thesis_is_not_monitored(): void
    {
        $strategy = $this->strategyWithThesis(null);
        $test = $this->forwardTestWithSnapshot($strategy, ['trades_completed' => 30, 'net_max_drawdown_pct' => 25]);

        $this->assertFalse(app(KillSwitchMonitor::class)->evaluate($test)->isMonitored());
    }
}
