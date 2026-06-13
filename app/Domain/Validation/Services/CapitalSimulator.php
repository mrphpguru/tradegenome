<?php

namespace App\Domain\Validation\Services;

use App\Domain\Validation\DTOs\BacktestReport;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\DTOs\SimulationReport;
use App\Domain\Validation\DTOs\TradeOutcome;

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
    public function run(
        BacktestReport $backtest,
        float $startingCapital,
        CostModel $costs,
        float $capitalFraction = 1.0,
    ): SimulationReport {
        $gross = $startingCapital;
        $net = $startingCapital;
        $grossCurve = [$startingCapital];
        $netCurve = [$startingCapital];

        $totBrokerage = $totExchange = $totStt = $totSlippage = 0.0;
        $ruin = false;

        foreach ($backtest->outcomes as $outcome) {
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
            $turnover = $entryNotional + $exitNotional;
            $sellNotional = $outcome->direction->sign() > 0 ? $exitNotional : $entryNotional;

            $brokerage = $costs->brokeragePerOrder * 2;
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
