<?php

namespace Tests\Feature\Domain\Ledger;

use App\Domain\Ledger\Actions\RecordVerdictAction;
use App\Domain\Ledger\Exceptions\LedgerRecordImmutableException;
use App\Domain\Ledger\Models\LearningLedgerRecord;
use App\Domain\Validation\DTOs\BacktestReport;
use App\Domain\Validation\DTOs\BacktestSummary;
use App\Domain\Validation\DTOs\CapitalPlan;
use App\Domain\Validation\DTOs\FailureCriteria;
use App\Domain\Validation\DTOs\RegimeExpectation;
use App\Domain\Validation\DTOs\StrategyThesisData;
use App\Domain\Validation\DTOs\ThesisExpectations;
use App\Domain\Validation\DTOs\ThesisVsRealityReport;
use App\Domain\Validation\Enums\CapitalPlanMode;
use App\Domain\Validation\Enums\DeployVerdict;
use App\Domain\Validation\Enums\EdgeThesis;
use App\Domain\Validation\Enums\HoldingExpectation;
use App\Domain\Validation\Enums\PredictedFailure;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Enums\ThesisIntent;
use App\Domain\Validation\Enums\TradeFrequency;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Models\StrategyThesis;
use App\Domain\Validation\Services\ThesisVsRealityAssembler;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RecordVerdictActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_records_an_immutable_ledger_entry_from_a_graded_verdict(): void
    {
        $strategy = $this->strategy();
        $this->thesis($strategy, confidence: 7);
        $summary = $this->summary(tradeCount: 30, winRate: 40, pf: 1.13, net: -25.0, maxDd: 25.8);
        $report = $this->assemble($strategy, $summary);

        $record = app(RecordVerdictAction::class)->record($strategy->fresh(), $report, $summary);

        $this->assertNotNull($record);
        $this->assertSame($strategy->id, $record->strategy_definition_id);
        $this->assertSame(EdgeThesis::TrendPersistence, $record->edge_thesis);
        $this->assertSame(DeployVerdict::DoNotDeploy, $record->overall);
        $this->assertSame(7, $record->confidence_before);
        $this->assertSame(30, $record->trade_count);
        $this->assertSame('-25.00', $record->net_return_pct);
        // Snapshots preserve both sides + the graded lines for audit.
        $this->assertSame('trend_persistence', $record->declared['edge_thesis']);
        $this->assertEquals(40, $record->actual['win_rate_pct']); // JSON round-trips 40.0 → 40
        $this->assertNotEmpty($record->rows);
    }

    public function test_is_idempotent_one_record_per_study(): void
    {
        $strategy = $this->strategy();
        $this->thesis($strategy, confidence: 6);
        $summary = $this->summary(tradeCount: 20, winRate: 50, pf: 1.5, net: 5.0, maxDd: 8.0);
        $report = $this->assemble($strategy, $summary);
        $action = app(RecordVerdictAction::class);

        $first = $action->record($strategy->fresh(), $report, $summary);
        $second = $action->record($strategy->fresh(), $report, $summary);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, LearningLedgerRecord::query()->where('strategy_definition_id', $strategy->id)->count());
    }

    public function test_a_recorded_entry_is_immutable(): void
    {
        $strategy = $this->strategy();
        $this->thesis($strategy, confidence: 5);
        $summary = $this->summary(tradeCount: 15, winRate: 50, pf: 1.2, net: 2.0, maxDd: 5.0);
        $record = app(RecordVerdictAction::class)->record($strategy->fresh(), $this->assemble($strategy, $summary), $summary);

        $this->expectException(LedgerRecordImmutableException::class);
        $record->update(['confidence_after' => 1]);
    }

    public function test_skips_when_there_is_no_thesis_or_no_evidence(): void
    {
        // No thesis.
        $noThesis = $this->strategy();
        $summary = $this->summary(tradeCount: 30, winRate: 50, pf: 1.5, net: 5, maxDd: 5);
        $this->assertNull(app(RecordVerdictAction::class)->record($noThesis->fresh(), $this->assemble($noThesis, $summary), $summary));

        // Thesis but zero trades.
        $noEvidence = $this->strategy();
        $this->thesis($noEvidence, confidence: 5);
        $empty = $this->summary(tradeCount: 0, winRate: 0, pf: null, net: 0, maxDd: 0);
        $this->assertNull(app(RecordVerdictAction::class)->record($noEvidence->fresh(), $this->assemble($noEvidence, $empty), $empty));

        $this->assertSame(0, LearningLedgerRecord::query()->count());
    }

    // ---- helpers -----------------------------------------------------------

    private function assemble(StrategyDefinition $strategy, BacktestSummary $summary): ThesisVsRealityReport
    {
        return app(ThesisVsRealityAssembler::class)->assembleFrom(
            $strategy->fresh(),
            $summary,
            $this->report($summary->tradeCount),
            [],
        );
    }

    private function strategy(): StrategyDefinition
    {
        return StrategyDefinition::create([
            'name' => 'EMA Triple Trend', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1',
            'created_by' => null, 'ruleset' => ['entry' => ['all' => []]], 'metadata_json' => [],
        ]);
    }

    private function thesis(StrategyDefinition $strategy, int $confidence): void
    {
        StrategyThesis::record($strategy, User::factory()->create(), new StrategyThesisData(
            intent: ThesisIntent::OwnIdea,
            edgeThesis: EdgeThesis::TrendPersistence,
            frequency: TradeFrequency::Swing,
            holding: HoldingExpectation::Hours,
            regime: new RegimeExpectation(works: [Regime::TrendingUp]),
            failureCriteria: new FailureCriteria(maxDrawdownPct: 10, minWinRatePct: 50, beatFd: true),
            capitalPlan: new CapitalPlan(CapitalPlanMode::FixedAmount, 100000),
            confidence: $confidence,
            predictedFailure: PredictedFailure::TrendDisappeared,
            expectations: new ThesisExpectations(winRatePct: 60, profitFactor: 1.5),
        ));
    }

    private function summary(int $tradeCount, float $winRate, ?float $pf, float $net, float $maxDd): BacktestSummary
    {
        return new BacktestSummary(
            tradeCount: $tradeCount, winRatePct: $tradeCount > 0 ? $winRate : null, profitFactor: $pf,
            expectancyPct: 0.0, netReturnPct: $net, netMaxDrawdownPct: $maxDd, grossReturnPct: $net + 1.0,
        );
    }

    private function report(int $tradeCount): BacktestReport
    {
        return new BacktestReport(
            strategy: 'S', instrument: 'NIFTY',
            from: CarbonImmutable::parse('2026-05-14'), to: CarbonImmutable::parse('2026-06-13'),
            granularity: 'm1', barsScanned: 0, tradeCount: $tradeCount,
            avgReturnPct: 0.0, minReturnPct: 0.0, maxReturnPct: 0.0,
            avgMfePct: 0.0, avgMaePct: 0.0, avgHoldingBars: 5.0, outcomes: [],
        );
    }
}
