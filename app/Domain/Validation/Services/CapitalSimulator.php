<?php

namespace App\Domain\Validation\Services;

use App\Domain\Validation\DTOs\BacktestReport;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\DTOs\SimulationReport;
use App\Domain\Validation\DTOs\TradeOutcome;
use App\Domain\Validation\Position\PositionLeg;

/**
 * Answers the only question that matters before risking money: does the strategy still make
 * money after realistic costs? (Validation context, Mode A.) Walks a TradeOutcome stream in
 * order, sizes each trade off the running NET capital (one position at a time, compounding),
 * and tracks two capital curves — gross (zero costs) and net (after brokerage + exchange +
 * STT + slippage) — so the cost drag is visible directly. Pure + deterministic.
 *
 * Sizing treats the instrument price as a per-unit tradable price with cash-style sizing
 * (qty = floor(deployable / entryPrice)); lot sizes / margin are out of scope here (see the
 * SimulationReport risks). The same qty drives both curves, so they differ ONLY by cost.
 */
final class CapitalSimulator
{
    /**
     * @param  array<int, PositionLeg[]>  $legsByTrade  per-trade lot legs (index-aligned with
     *                                                   $backtest->outcomes). When supplied, the
     *                                                   trade is sized at its fixed position
     *                                                   quantity and PnL is the sum of its legs;
     *                                                   when empty, the legacy cash-style path runs.
     */
    public function run(
        BacktestReport $backtest,
        float $startingCapital,
        CostModel $costs,
        float $capitalFraction = 1.0,
        array $legsByTrade = [],
    ): SimulationReport {
        $gross = $startingCapital;
        $net = $startingCapital;
        $grossCurve = [$startingCapital];
        $netCurve = [$startingCapital];

        $totBrokerage = $totExchange = $totStt = $totSlippage = 0.0;
        $ruin = false;

        foreach ($backtest->outcomes as $i => $outcome) {
            $legs = $legsByTrade[$i] ?? null;

            if ($legs !== null && $legs !== []) {
                [$qty, $grossPnl, $entryNotional, $exitNotional, $exitOrders] = $this->sizeFromLegs($outcome, $legs);
            } else {
                $deployable = $net * $capitalFraction;
                $qty = (int) floor($deployable / $outcome->entryPrice);
                if ($qty < 1) {
                    $grossCurve[] = round($gross, 2);   // can't size a position — capital stands still
                    $netCurve[] = round($net, 2);

                    continue;
                }
                $grossPnl = $this->grossPnl($outcome, $qty);
                $entryNotional = $qty * $outcome->entryPrice;
                $exitNotional = $qty * $outcome->exitPrice;
                $exitOrders = 1;
            }

            $turnover = $entryNotional + $exitNotional;
            $sellNotional = $outcome->direction->sign() > 0 ? $exitNotional : $entryNotional;

            // One entry order + one order per exit leg (a partial booking is an extra order).
            $brokerage = $costs->brokeragePerOrder * (1 + $exitOrders);
            $exchange = $costs->exchangeFeeBps / 10000 * $turnover;
            $stt = $costs->sttBps / 10000 * $sellNotional;
            $slippage = $costs->slippageBps / 10000 * $turnover;
            $cost = $brokerage + $exchange + $stt + $slippage;

            $totBrokerage += $brokerage;
            $totExchange += $exchange;
            $totStt += $stt;
            $totSlippage += $slippage;

            $gross += $grossPnl;
            $net += $grossPnl - $cost;

            $grossCurve[] = round($gross, 2);
            $netCurve[] = round($net, 2);

            if ($net <= 0) {
                $ruin = true;
                break;
            }
        }

        return new SimulationReport(
            strategy: $backtest->strategy,
            instrument: $backtest->instrument,
            from: $backtest->from,
            to: $backtest->to,
            granularity: $backtest->granularity,
            startingCapital: $startingCapital,
            tradeCount: $backtest->tradeCount,
            costs: $costs,
            grossFinalCapital: round($gross, 2),
            netFinalCapital: round($net, 2),
            grossReturnPct: round(($gross - $startingCapital) / $startingCapital * 100, 2),
            netReturnPct: round(($net - $startingCapital) / $startingCapital * 100, 2),
            grossMaxDrawdownPct: $this->maxDrawdownPct($grossCurve),
            netMaxDrawdownPct: $this->maxDrawdownPct($netCurve),
            netCagrPct: $this->cagrPct($startingCapital, $net, $backtest),
            totalBrokerage: round($totBrokerage, 2),
            totalExchangeFees: round($totExchange, 2),
            totalStt: round($totStt, 2),
            totalSlippage: round($totSlippage, 2),
            ruin: $ruin,
            grossCurve: $grossCurve,
            netCurve: $netCurve,
        );
    }

    private function grossPnl(TradeOutcome $o, int $qty): float
    {
        return $qty * ($o->exitPrice - $o->entryPrice) * $o->direction->sign();
    }

    /**
     * Size and price a trade from its lot legs (fixed position quantity, not cash-style).
     *
     * @param  PositionLeg[]  $legs
     * @return array{0:int,1:float,2:float,3:float,4:int}  [qty, grossPnl, entryNotional, exitNotional, exitOrders]
     */
    private function sizeFromLegs(TradeOutcome $outcome, array $legs): array
    {
        $qty = 0;
        $grossPnl = 0.0;
        $exitNotional = 0.0;
        foreach ($legs as $leg) {
            $qty += $leg->quantity;
            $grossPnl += $leg->pnlPoints();
            $exitNotional += $leg->quantity * $leg->exitPrice;
        }

        return [$qty, $grossPnl, $qty * $outcome->entryPrice, $exitNotional, count($legs)];
    }

    /** @param float[] $curve */
    private function maxDrawdownPct(array $curve): float
    {
        $peak = $curve[0];
        $maxDd = 0.0;
        foreach ($curve as $value) {
            $peak = max($peak, $value);
            if ($peak > 0) {
                $maxDd = max($maxDd, ($peak - $value) / $peak);
            }
        }

        return round($maxDd * 100, 2);
    }

    private function cagrPct(float $start, float $end, BacktestReport $backtest): float
    {
        if ($end <= 0) {
            return -100.0; // total loss
        }
        $years = max($backtest->from->diffInDays($backtest->to) / 365.25, 1 / 365.25);

        return round((($end / $start) ** (1 / $years) - 1) * 100, 2);
    }
}
