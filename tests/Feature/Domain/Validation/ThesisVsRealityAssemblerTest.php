<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Validation\DTOs\BacktestReport;
use App\Domain\Validation\DTOs\BacktestSummary;
use App\Domain\Validation\DTOs\CapitalPlan;
use App\Domain\Validation\DTOs\FailureCriteria;
use App\Domain\Validation\DTOs\RegimeExpectation;
use App\Domain\Validation\DTOs\RegimePerformance;
use App\Domain\Validation\DTOs\StrategyThesisData;
use App\Domain\Validation\DTOs\ThesisExpectations;
use App\Domain\Validation\DTOs\ThesisVsRealityReport;
use App\Domain\Validation\DTOs\VerdictRow;
use App\Domain\Validation\Enums\CapitalPlanMode;
use App\Domain\Validation\Enums\DeployVerdict;
use App\Domain\Validation\Enums\EdgeThesis;
use App\Domain\Validation\Enums\HoldingExpectation;
use App\Domain\Validation\Enums\PredictedFailure;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Enums\ThesisIntent;
use App\Domain\Validation\Enums\TradeFrequency;
use App\Domain\Validation\Enums\VerdictOutcome;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Models\StrategyThesis;
use App\Domain\Validation\Services\ThesisVsRealityAssembler;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ThesisVsRealityAssemblerTest extends TestCase
{
    use RefreshDatabase;

    public function test_grades_an_over_traded_under_performing_thesis_as_do_not_deploy(): void
    {
        $strategy = $this->strategy(['claim' => 'win rate 80-90%']);
        $this->thesis($strategy,
            expectations: new ThesisExpectations(winRatePct: 60, profitFactor: 1.5, monthlyTrades: 20, drawdownPct: 10),
            failure: new FailureCriteria(maxDrawdownPct: 10, minWinRatePct: 50, minProfitFactor: 1.2, beatFd: true),
            regime: new RegimeExpectation(works: [Regime::TrendingUp], avoid: [Regime::RangeBound]),
            confidence: 7, holding: HoldingExpectation::Hours,
        );

        $report = $this->assemble(
            $strategy,
            $this->summary(tradeCount: 30, winRate: 40, pf: 1.13, net: -25.0, maxDd: 25.8),
            $this->report(tradeCount: 30, avgHoldingBars: 8.0, granularity: 'm1'), // 8 m1 bars → ran as a scalp
            [
                new RegimePerformance(Regime::TrendingUp, 18, 55.0, 1.40, 0.4),
                new RegimePerformance(Regime::RangeBound, 12, 25.0, 0.50, -0.6),
            ],
        );

        $this->assertSame(DeployVerdict::DoNotDeploy, $report->overall);
        $this->assertSame(7, $report->confidenceBefore);
        $this->assertSame(1, $report->confidenceAfter);   // tally floored — many misses + 4 breaches
        $this->assertSame(6, $report->confidenceGap());    // declared 7, reality 1 → overconfident

        $this->assertSame(VerdictOutcome::NotSupported, $this->row($report, 'Win rate')->outcome);
        $this->assertSame(VerdictOutcome::NotSupported, $this->row($report, 'Max drawdown')->outcome);
        $this->assertSame(VerdictOutcome::Caution, $this->row($report, 'Trade frequency')->outcome);
        $this->assertSame(VerdictOutcome::Caution, $this->row($report, 'Holding')->outcome); // scalp drift
        $this->assertSame(VerdictOutcome::NotSupported, $this->row($report, 'Edge thesis')->outcome);
        $this->assertSame(VerdictOutcome::Supported, $this->row($report, 'Regime read')->outcome); // read held
        $this->assertSame(VerdictOutcome::NotSupported, $this->row($report, 'Kill: Min win rate')->outcome);
        $this->assertSame(VerdictOutcome::Caution, $this->row($report, 'Confidence')->outcome);
    }

    public function test_grades_a_passing_thesis_as_deploy(): void
    {
        $strategy = $this->strategy(); // no claim
        $this->thesis($strategy,
            expectations: new ThesisExpectations(winRatePct: 40, profitFactor: 1.0, monthlyTrades: 30, drawdownPct: 30),
            failure: new FailureCriteria(maxDrawdownPct: 30, minWinRatePct: 35, minProfitFactor: 1.0, beatFd: true),
            regime: new RegimeExpectation(works: [Regime::TrendingUp]),
            confidence: 6, holding: HoldingExpectation::Hours,
        );

        $report = $this->assemble(
            $strategy,
            $this->summary(tradeCount: 30, winRate: 45, pf: 1.30, net: 8.0, maxDd: 12.0),
            $this->report(tradeCount: 30, avgHoldingBars: 3.0, granularity: 'h1'), // 3h → matches "Hours"
            [new RegimePerformance(Regime::TrendingUp, 30, 45.0, 1.30, 0.3)],
        );

        $this->assertSame(DeployVerdict::Deploy, $report->overall);
        $this->assertSame(10, $report->confidenceAfter);          // all green → clamped at 10
        $this->assertSame(VerdictOutcome::Supported, $this->row($report, 'Holding')->outcome);
        $this->assertNull($this->maybeRow($report, 'Claim'));     // no claim → no row
    }

    public function test_no_thesis_is_inconclusive(): void
    {
        $strategy = $this->strategy();

        $report = $this->assemble($strategy, $this->summary(tradeCount: 30, winRate: 50, pf: 1.5, net: 5, maxDd: 5), $this->report(30, 4.0, 'm1'), []);

        $this->assertFalse($report->hasThesis);
        $this->assertSame(DeployVerdict::Inconclusive, $report->overall);
        $this->assertSame([], $report->rows);
    }

    public function test_too_few_trades_is_inconclusive_with_ungraded_calibration(): void
    {
        $strategy = $this->strategy();
        $this->thesis($strategy,
            expectations: new ThesisExpectations(winRatePct: 50),
            failure: new FailureCriteria(maxDrawdownPct: 50),
            regime: new RegimeExpectation, confidence: 5, holding: HoldingExpectation::Hours,
        );

        $report = $this->assemble($strategy, $this->summary(tradeCount: 5, winRate: 80, pf: 3.0, net: 10, maxDd: 2), $this->report(5, 4.0, 'm1'), []);

        $this->assertSame(DeployVerdict::Inconclusive, $report->overall);
        $this->assertNull($report->confidenceAfter);
        $this->assertSame(VerdictOutcome::Insufficient, $this->row($report, 'Confidence')->outcome);
    }

    // ---- helpers -----------------------------------------------------------

    private function assemble(StrategyDefinition $strategy, BacktestSummary $summary, BacktestReport $report, array $breakdown): ThesisVsRealityReport
    {
        return app(ThesisVsRealityAssembler::class)->assembleFrom($strategy->fresh(), $summary, $report, $breakdown);
    }

    private function strategy(array $metadata = []): StrategyDefinition
    {
        return StrategyDefinition::create([
            'name' => 'EMA Triple Trend', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1',
            'created_by' => null, 'ruleset' => ['entry' => ['all' => []]], 'metadata_json' => $metadata,
        ]);
    }

    private function thesis(StrategyDefinition $strategy, ThesisExpectations $expectations, FailureCriteria $failure, RegimeExpectation $regime, int $confidence, HoldingExpectation $holding): void
    {
        StrategyThesis::record($strategy, User::factory()->create(), new StrategyThesisData(
            intent: ThesisIntent::OwnIdea,
            edgeThesis: EdgeThesis::TrendPersistence,
            frequency: TradeFrequency::Swing,
            holding: $holding,
            regime: $regime,
            failureCriteria: $failure,
            capitalPlan: new CapitalPlan(CapitalPlanMode::FixedAmount, 100000),
            confidence: $confidence,
            predictedFailure: PredictedFailure::TrendDisappeared,
            expectations: $expectations,
        ));
    }

    private function summary(int $tradeCount, float $winRate, ?float $pf, float $net, float $maxDd): BacktestSummary
    {
        return new BacktestSummary(
            tradeCount: $tradeCount, winRatePct: $winRate, profitFactor: $pf,
            expectancyPct: 0.0, netReturnPct: $net, netMaxDrawdownPct: $maxDd, grossReturnPct: $net + 1.0,
        );
    }

    private function report(int $tradeCount, float $avgHoldingBars, string $granularity): BacktestReport
    {
        return new BacktestReport(
            strategy: 'S', instrument: 'NIFTY',
            from: CarbonImmutable::parse('2026-05-14'), to: CarbonImmutable::parse('2026-06-13'),
            granularity: $granularity, barsScanned: 0, tradeCount: $tradeCount,
            avgReturnPct: 0.0, minReturnPct: 0.0, maxReturnPct: 0.0,
            avgMfePct: 0.0, avgMaePct: 0.0, avgHoldingBars: $avgHoldingBars, outcomes: [],
        );
    }

    private function row(ThesisVsRealityReport $r, string $category): VerdictRow
    {
        $row = $this->maybeRow($r, $category);
        $this->assertNotNull($row, "Verdict row '{$category}' not found");

        return $row;
    }

    private function maybeRow(ThesisVsRealityReport $r, string $category): ?VerdictRow
    {
        foreach ($r->rows as $row) {
            if ($row->category === $category) {
                return $row;
            }
        }

        return null;
    }
}
