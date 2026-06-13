<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Validation\DTOs\BacktestReport;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\DTOs\TradeOutcome;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\Services\CapitalSimulator;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class CapitalSimulatorTest extends TestCase
{
    private function outcome(float $entry, float $exit, Direction $dir = Direction::Bull): TradeOutcome
    {
        $at = CarbonImmutable::parse('2026-06-10 09:15:00');

        return new TradeOutcome($dir, $at, $entry, $at->addMinutes(5), $exit, 0.0, 0.0, 0.0, 5, ExitKind::Signal);
    }

    /** @param TradeOutcome[] $outcomes */
    private function backtest(array $outcomes, string $from = '2026-06-01', string $to = '2026-06-30'): BacktestReport
    {
        return new BacktestReport(
            strategy: 'S', instrument: 'NIFTY',
            from: CarbonImmutable::parse($from), to: CarbonImmutable::parse($to),
            granularity: 'm1', barsScanned: 0, tradeCount: count($outcomes),
            avgReturnPct: 0.0, minReturnPct: 0.0, maxReturnPct: 0.0,
            avgMfePct: 0.0, avgMaePct: 0.0, avgHoldingBars: 0.0,
            outcomes: $outcomes,
        );
    }

    private function zeroCost(): CostModel
    {
        return new CostModel(brokeragePerOrder: 0, exchangeFeeBps: 0, sttBps: 0, slippageBps: 0);
    }

    public function test_gross_equals_net_with_zero_costs(): void
    {
        // qty = floor(100000/100) = 1000; +10/unit → +10,000.
        $report = (new CapitalSimulator)->run($this->backtest([$this->outcome(100, 110)]), 100000, $this->zeroCost());

        $this->assertSame(110000.0, $report->grossFinalCapital);
        $this->assertSame(110000.0, $report->netFinalCapital);
        $this->assertSame(10.0, $report->netReturnPct);
        $this->assertSame(0.0, $report->totalCosts());
        $this->assertSame([100000.0, 110000.0], $report->netCurve);
    }

    public function test_flat_brokerage_only_hits_net_not_gross(): void
    {
        $costs = new CostModel(brokeragePerOrder: 20, exchangeFeeBps: 0, sttBps: 0, slippageBps: 0);
        $report = (new CapitalSimulator)->run($this->backtest([$this->outcome(100, 110)]), 100000, $costs);

        $this->assertSame(110000.0, $report->grossFinalCapital);
        $this->assertSame(109960.0, $report->netFinalCapital);   // 2 orders × ₹20
        $this->assertSame(40.0, $report->totalBrokerage);
    }

    public function test_turnover_and_sell_side_cost_components(): void
    {
        // qty 1000; entry notional 100k, exit notional 110k, turnover 210k, sell side = exit (long).
        $costs = new CostModel(brokeragePerOrder: 0, exchangeFeeBps: 10, sttBps: 10, slippageBps: 10);
        $report = (new CapitalSimulator)->run($this->backtest([$this->outcome(100, 110)]), 100000, $costs);

        $this->assertSame(210.0, $report->totalExchangeFees);    // 10bps × 210k turnover
        $this->assertSame(110.0, $report->totalStt);             // 10bps × 110k sell notional
        $this->assertSame(210.0, $report->totalSlippage);        // 10bps × 210k turnover
        $this->assertSame(530.0, $report->totalCosts());
        $this->assertSame(109470.0, $report->netFinalCapital);
    }

    public function test_max_drawdown_on_the_curve(): void
    {
        $report = (new CapitalSimulator)->run(
            $this->backtest([$this->outcome(100, 110), $this->outcome(110, 99)]),
            100000,
            $this->zeroCost(),
        );

        // gross curve 100k → 110k → 99k; peak 110k, trough 99k → 10% drawdown.
        $this->assertSame(99000.0, $report->grossFinalCapital);
        $this->assertSame(10.0, $report->grossMaxDrawdownPct);
    }

    public function test_short_squeeze_can_cause_ruin(): void
    {
        // short 10 units @100; price triples to 300 → −2,000 on ₹1,000 capital.
        $report = (new CapitalSimulator)->run(
            $this->backtest([$this->outcome(100, 300, Direction::Bear)]),
            1000,
            $this->zeroCost(),
        );

        $this->assertTrue($report->ruin);
        $this->assertLessThanOrEqual(0, $report->netFinalCapital);
        $this->assertSame(-100.0, $report->netCagrPct);
    }

    public function test_cagr_over_a_one_year_window(): void
    {
        $report = (new CapitalSimulator)->run(
            $this->backtest([$this->outcome(100, 110)], '2025-06-01', '2026-06-01'),
            100000,
            $this->zeroCost(),
        );

        $this->assertEqualsWithDelta(10.0, $report->netCagrPct, 0.2); // +10% over ~1 year
    }

    public function test_unaffordable_trade_is_skipped_flat(): void
    {
        // capital below one unit's price → no position, curve stands still.
        $report = (new CapitalSimulator)->run($this->backtest([$this->outcome(5000, 5500)]), 1000, $this->zeroCost());

        $this->assertSame(1000.0, $report->netFinalCapital);
        $this->assertSame([1000.0, 1000.0], $report->netCurve);
    }
}
