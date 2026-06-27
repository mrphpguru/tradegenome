<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Validation\DTOs\BacktestReport;
use App\Domain\Validation\DTOs\TradeOutcome;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Services\LabBacktestService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * LabBacktestService::regimeBreakdown — the Phase 3A §2.5 PF-by-regime cohort split.
 * Pure over a BacktestReport's regime-tagged outcomes (no DB / dataset needed).
 */
class RegimeBreakdownTest extends TestCase
{
    private function outcome(Regime $regime, float $returnPct): TradeOutcome
    {
        $at = CarbonImmutable::parse('2026-06-10 09:15:00');

        return new TradeOutcome(
            direction: Direction::Bull,
            entryAt: $at,
            entryPrice: 100.0,
            exitAt: $at->addMinute(),
            exitPrice: 100.0 + $returnPct,
            returnPct: $returnPct,
            mfePct: 0.0,
            maePct: 0.0,
            holdingBars: 1,
            exitReason: ExitKind::Signal,
            regime: $regime,
        );
    }

    /** @param TradeOutcome[] $outcomes */
    private function report(array $outcomes): BacktestReport
    {
        return new BacktestReport(
            strategy: 'S', instrument: 'NIFTY',
            from: CarbonImmutable::parse('2026-06-10'), to: CarbonImmutable::parse('2026-06-11'),
            granularity: 'm1', barsScanned: 0, tradeCount: count($outcomes),
            avgReturnPct: 0.0, minReturnPct: 0.0, maxReturnPct: 0.0,
            avgMfePct: 0.0, avgMaePct: 0.0, avgHoldingBars: 0.0,
            outcomes: $outcomes,
        );
    }

    public function test_splits_pf_win_rate_and_expectancy_per_regime(): void
    {
        $report = $this->report([
            $this->outcome(Regime::TrendingUp, 3.0),
            $this->outcome(Regime::TrendingUp, 1.0),
            $this->outcome(Regime::TrendingUp, -1.0),
            $this->outcome(Regime::RangeBound, -2.0),
            $this->outcome(Regime::RangeBound, -1.0),
            $this->outcome(Regime::Volatile, 5.0),
        ]);

        $rows = app(LabBacktestService::class)->regimeBreakdown($report);

        // Most-traded regime first.
        $this->assertSame(
            [Regime::TrendingUp, Regime::RangeBound, Regime::Volatile],
            array_map(fn ($r) => $r->regime, $rows),
        );

        // TrendingUp: wins {3,1}=4, loss {1}=1 → PF 4.0, win 2/3, exp (3+1-1)/3.
        $this->assertSame(3, $rows[0]->tradeCount);
        $this->assertSame(66.7, $rows[0]->winRatePct);
        $this->assertSame(4.0, $rows[0]->profitFactor);
        $this->assertSame(1.0, $rows[0]->expectancyPct);

        // RangeBound: no wins, loss 3 → PF 0.0 (loss > 0, defined).
        $this->assertSame(2, $rows[1]->tradeCount);
        $this->assertSame(0.0, $rows[1]->winRatePct);
        $this->assertSame(0.0, $rows[1]->profitFactor);
        $this->assertSame(-1.5, $rows[1]->expectancyPct);

        // Volatile: no losses → PF undefined (null).
        $this->assertSame(1, $rows[2]->tradeCount);
        $this->assertSame(100.0, $rows[2]->winRatePct);
        $this->assertNull($rows[2]->profitFactor);
        $this->assertSame(5.0, $rows[2]->expectancyPct);
    }

    public function test_empty_report_yields_no_rows(): void
    {
        $this->assertSame([], app(LabBacktestService::class)->regimeBreakdown($this->report([])));
    }
}
