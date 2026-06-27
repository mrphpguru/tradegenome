<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\Contracts\RegimeClassifier;
use App\Domain\Validation\DTOs\BacktestReport;
use App\Domain\Validation\DTOs\EvaluationReport;
use App\Domain\Validation\DTOs\TradeEvent;
use App\Domain\Validation\DTOs\TradeOutcome;
use App\Domain\Validation\Enums\Regime;

/**
 * Turns a completed-trade stream into realized trade outcomes (Validation context, Mode A).
 * Consumes the StrategyEvaluator's `EvaluationReport` plus the same `Bar[]` it ran on, and for
 * each `TradeEvent` derives the numbers the entry/exit prices alone can't give: a
 * direction-aware return %, and MFE/MAE % over the bar path the trade actually spanned.
 *
 * Pure + deterministic. Still NO money — no PnL, brokerage, taxes, equity curve, or sizing;
 * those are the CapitalSimulator's job. The bars are required because MFE/MAE are path
 * properties (the highs/lows between entry and exit), not endpoints.
 *
 * Each outcome is also tagged with the market regime AT ENTRY (Phase 3A PF-by-regime — wiring
 * the existing RegimeClassifier onto trades). The classifier is optional so `new BacktestEngine`
 * stays valid (regime → Unknown); the container injects the real one in production.
 */
final class BacktestEngine
{
    /** Bars of context leading into the entry bar used to characterise the entry regime. */
    private const REGIME_LOOKBACK_BARS = 20;

    public function __construct(private readonly ?RegimeClassifier $regimes = null) {}

    /** @param Bar[] $bars the exact window the evaluation ran on (ascending) */
    public function run(EvaluationReport $evaluation, array $bars): BacktestReport
    {
        $indexByTs = [];
        foreach ($bars as $i => $bar) {
            $indexByTs[$bar->ts->getTimestamp()] = $i;
        }

        $outcomes = array_map(fn (TradeEvent $t) => $this->outcome($t, $bars, $indexByTs), $evaluation->trades);

        $returns = array_map(fn (TradeOutcome $o) => $o->returnPct, $outcomes);
        $mfes = array_map(fn (TradeOutcome $o) => $o->mfePct, $outcomes);
        $maes = array_map(fn (TradeOutcome $o) => $o->maePct, $outcomes);
        $holds = array_map(fn (TradeOutcome $o) => $o->holdingBars, $outcomes);

        return new BacktestReport(
            strategy: $evaluation->strategy,
            instrument: $evaluation->instrument,
            from: $evaluation->from,
            to: $evaluation->to,
            granularity: $evaluation->granularity,
            barsScanned: $evaluation->barsScanned,
            tradeCount: count($outcomes),
            avgReturnPct: $this->mean($returns),
            minReturnPct: $returns === [] ? 0.0 : round(min($returns), 4),
            maxReturnPct: $returns === [] ? 0.0 : round(max($returns), 4),
            avgMfePct: $this->mean($mfes),
            avgMaePct: $this->mean($maes),
            avgHoldingBars: $holds === [] ? 0.0 : round(array_sum($holds) / count($holds), 1),
            outcomes: $outcomes,
        );
    }

    /**
     * @param  Bar[]  $bars
     * @param  array<int, int>  $indexByTs
     */
    private function outcome(TradeEvent $trade, array $bars, array $indexByTs): TradeOutcome
    {
        $sign = $trade->direction->sign();
        $entry = $trade->entryPrice;
        $returnPct = round($sign * ($trade->exitPrice - $entry) / $entry * 100, 4);

        // Path = bars held after entry, through the exit bar (entry fills at the entry bar's
        // close, so excursion is measured over the bars the position was actually open).
        $entryIdx = $indexByTs[$trade->entryAt->getTimestamp()] ?? null;
        $exitIdx = $indexByTs[$trade->exitAt->getTimestamp()] ?? null;

        $mfe = 0.0;
        $mae = 0.0;
        if ($entryIdx !== null && $exitIdx !== null) {
            for ($i = $entryIdx + 1; $i <= $exitIdx; $i++) {
                $favPrice = $sign > 0 ? $bars[$i]->high : $bars[$i]->low;   // best the position saw
                $advPrice = $sign > 0 ? $bars[$i]->low : $bars[$i]->high;   // worst the position saw
                $mfe = max($mfe, $sign * ($favPrice - $entry) / $entry * 100);
                $mae = min($mae, $sign * ($advPrice - $entry) / $entry * 100);
            }
        }

        return new TradeOutcome(
            direction: $trade->direction,
            entryAt: $trade->entryAt,
            entryPrice: $entry,
            exitAt: $trade->exitAt,
            exitPrice: $trade->exitPrice,
            returnPct: $returnPct,
            mfePct: round($mfe, 4),
            maePct: round($mae, 4),
            holdingBars: $trade->barsHeld,
            exitReason: $trade->exitReason,
            regime: $this->regimeAt($entryIdx, $bars),
        );
    }

    /**
     * The market regime as of entry — the lookback window of bars ending at (and including) the
     * entry bar. Unknown when there's no classifier, no entry index, or too little context.
     *
     * @param  Bar[]  $bars
     */
    private function regimeAt(?int $entryIdx, array $bars): Regime
    {
        if ($this->regimes === null || $entryIdx === null) {
            return Regime::Unknown;
        }

        $start = max(0, $entryIdx - (self::REGIME_LOOKBACK_BARS - 1));
        $window = array_slice($bars, $start, $entryIdx - $start + 1);

        return $this->regimes->classify($window);
    }

    /** @param float[] $values */
    private function mean(array $values): float
    {
        return $values === [] ? 0.0 : round(array_sum($values) / count($values), 4);
    }
}
