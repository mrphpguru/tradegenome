<?php

namespace App\Domain\Validation\DTOs;

use Carbon\CarbonImmutable;

/**
 * Result of running a TradeOutcome stream through the CapitalSimulator (Validation context,
 * Mode A): the gross and net capital curves and the headline money questions — final capital,
 * max drawdown, CAGR-style return — plus a cost-impact breakdown. Gross = the same positions
 * with zero costs; net = after brokerage + exchange + STT + slippage. `ruin` is set if net
 * capital was wiped out mid-run.
 */
final readonly class SimulationReport
{
    /**
     * @param  float[]  $grossCurve  capital after each trade, prefixed with the starting value
     * @param  float[]  $netCurve
     */
    public function __construct(
        public string $strategy,
        public string $instrument,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $granularity,
        public float $startingCapital,
        public int $tradeCount,
        public CostModel $costs,
        public float $grossFinalCapital,
        public float $netFinalCapital,
        public float $grossReturnPct,
        public float $netReturnPct,
        public float $grossMaxDrawdownPct,
        public float $netMaxDrawdownPct,
        public float $netCagrPct,
        public float $totalBrokerage,
        public float $totalExchangeFees,
        public float $totalStt,
        public float $totalSlippage,
        public bool $ruin,
        public array $grossCurve,
        public array $netCurve,
    ) {}

    public function totalCosts(): float
    {
        return round($this->totalBrokerage + $this->totalExchangeFees + $this->totalStt + $this->totalSlippage, 2);
    }

    /** Costs as a share of the gross profit they ate into (0 when there was no gross profit). */
    public function costDragPct(): float
    {
        $grossProfit = $this->grossFinalCapital - $this->startingCapital;

        return $grossProfit > 0 ? round($this->totalCosts() / $grossProfit * 100, 1) : 0.0;
    }
}
