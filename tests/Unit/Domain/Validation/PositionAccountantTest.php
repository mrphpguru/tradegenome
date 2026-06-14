<?php

namespace Tests\Unit\Domain\Validation;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\DTOs\BacktestReport;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\DTOs\TradeOutcome;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\Position\PartialTarget;
use App\Domain\Validation\Position\PositionPlan;
use App\Domain\Validation\Services\CapitalSimulator;
use App\Domain\Validation\Services\PositionAccountant;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * The P3-M1 golden scenario: buy 3 lots, book 2 at +20, leave 1 runner that exits on signal.
 * Two lots must close at the target, one lot later, and the PnL + capital curve must reflect both.
 */
class PositionAccountantTest extends TestCase
{
    /** @return Bar[] */
    private function bars(): array
    {
        $mk = fn (string $t, float $high) => new Bar(CarbonImmutable::parse("2026-05-14 {$t}"), 100, $high, 100, 100, 1.0);

        return [
            $mk('09:35', 100),  // entry bar
            $mk('09:40', 110),  // not yet +20
            $mk('09:45', 121),  // high pierces 120 → partial books here
            $mk('09:50', 118),
            $mk('14:30', 115),  // runner (signal) exit bar
        ];
    }

    private function trade(): TradeOutcome
    {
        return new TradeOutcome(
            direction: Direction::Bull,
            entryAt: CarbonImmutable::parse('2026-05-14 09:35'),
            entryPrice: 100.0,
            exitAt: CarbonImmutable::parse('2026-05-14 14:30'),
            exitPrice: 115.0,
            returnPct: 15.0,
            mfePct: 21.0,
            maePct: 0.0,
            holdingBars: 4,
            exitReason: ExitKind::Signal,
        );
    }

    private function report(TradeOutcome $trade): BacktestReport
    {
        return new BacktestReport(
            strategy: 'EMA Triple Trend', instrument: 'NIFTY',
            from: CarbonImmutable::parse('2026-05-14 09:15'), to: CarbonImmutable::parse('2026-05-14 15:30'),
            granularity: 'm1', barsScanned: 5, tradeCount: 1,
            avgReturnPct: 15.0, minReturnPct: 15.0, maxReturnPct: 15.0,
            avgMfePct: 21.0, avgMaePct: 0.0, avgHoldingBars: 4.0, outcomes: [$trade],
        );
    }

    private function plan(): PositionPlan
    {
        return new PositionPlan(entryQuantity: 3, entryUnit: 'lots', partial: new PartialTarget(2, 20.0));
    }

    public function test_books_two_lots_at_target_and_runs_one_to_signal(): void
    {
        $legs = (new PositionAccountant)->apply($this->report($this->trade()), $this->bars(), $this->plan())[0];

        $this->assertCount(2, $legs);

        // Leg 1 — 2 lots booked at the +20 target, on the bar that pierced it.
        $this->assertSame(2, $legs[0]->quantity);
        $this->assertSame(120.0, $legs[0]->exitPrice);
        $this->assertSame(ExitKind::Target, $legs[0]->exitReason);
        $this->assertSame('09:45', $legs[0]->exitAt->format('H:i'));

        // Leg 2 — 1 lot runner exits later on the signal.
        $this->assertSame(1, $legs[1]->quantity);
        $this->assertSame(115.0, $legs[1]->exitPrice);
        $this->assertSame(ExitKind::Signal, $legs[1]->exitReason);
        $this->assertSame('14:30', $legs[1]->exitAt->format('H:i'));

        // PnL in points: 2×20 + 1×15 = 55.
        $this->assertSame(55.0, $legs[0]->pnlPoints() + $legs[1]->pnlPoints());
    }

    public function test_capital_curve_reflects_the_partial_and_runner(): void
    {
        $report = $this->report($this->trade());
        $legsByTrade = (new PositionAccountant)->apply($report, $this->bars(), $this->plan());

        $zeroCosts = new CostModel(0, 0, 0, 0);
        $sim = (new CapitalSimulator)->run($report, 100_000, $zeroCosts, 1.0, $legsByTrade);

        // Gross = starting + 55 points of PnL (3 lots priced as units).
        $this->assertSame(100_055.0, $sim->grossFinalCapital);
        $this->assertSame([100_000.0, 100_055.0], $sim->grossCurve);
        $this->assertFalse($sim->ruin);
    }

    public function test_per_leg_costs_make_the_runner_net_lower_than_gross(): void
    {
        $report = $this->report($this->trade());
        $legsByTrade = (new PositionAccountant)->apply($report, $this->bars(), $this->plan());

        // ₹20/order × (1 entry + 2 exit legs) = ₹60 brokerage alone.
        $sim = (new CapitalSimulator)->run($report, 100_000, new CostModel(20, 0, 0, 0), 1.0, $legsByTrade);

        $this->assertSame(100_055.0, $sim->grossFinalCapital);
        $this->assertSame(100_055.0 - 60.0, $sim->netFinalCapital);
    }

    public function test_target_never_touched_keeps_the_whole_position_as_one_leg(): void
    {
        $mk = fn (string $t, float $high) => new Bar(CarbonImmutable::parse("2026-05-14 {$t}"), 100, $high, 100, 100, 1.0);
        $bars = [$mk('09:35', 100), $mk('09:40', 108), $mk('14:30', 115)]; // never reaches 120

        $trade = new TradeOutcome(
            Direction::Bull, CarbonImmutable::parse('2026-05-14 09:35'), 100.0,
            CarbonImmutable::parse('2026-05-14 14:30'), 115.0, 15.0, 8.0, 0.0, 2, ExitKind::Signal,
        );
        $report = $this->report($trade);

        $legs = (new PositionAccountant)->apply($report, $bars, $this->plan())[0];

        $this->assertCount(1, $legs);
        $this->assertSame(3, $legs[0]->quantity);
        $this->assertSame(ExitKind::Signal, $legs[0]->exitReason);
    }

    public function test_no_partial_is_a_single_full_size_leg(): void
    {
        $plan = new PositionPlan(entryQuantity: 3, entryUnit: 'lots', partial: null);

        $legs = (new PositionAccountant)->apply($this->report($this->trade()), $this->bars(), $plan)[0];

        $this->assertCount(1, $legs);
        $this->assertSame(3, $legs[0]->quantity);
    }
}
