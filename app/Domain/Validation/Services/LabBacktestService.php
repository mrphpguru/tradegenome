<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Consumption\MarketDataRepository;
use App\Domain\MarketData\Identity\Services\InstrumentRegistry;
use App\Domain\Validation\DTOs\BacktestReport;
use App\Domain\Validation\DTOs\BacktestSummary;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\DTOs\LabBacktestResult;
use App\Domain\Validation\DTOs\RegimePerformance;
use App\Domain\Validation\DTOs\SimulationReport;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Position\PositionPlan;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Process\SequenceEvaluator;
use Carbon\CarbonImmutable;

/**
 * Runs the full Mode-A pipeline (evaluate → backtest → simulate) for the Strategy Lab Backtest
 * workspace and packages the result with the trader-facing summary metrics derived from it.
 * The engine stays untouched and descriptive; the conventional win-rate / profit-factor /
 * expectancy figures are computed here, as aggregations of the per-trade gross returns the
 * BacktestEngine already produces. Reads candles only through DatasetGateway (SSOT).
 */
final class LabBacktestService
{
    public function __construct(
        private readonly MarketDataRepository $marketData,
        private readonly InstrumentRegistry $instruments,
        private readonly StrategyEvaluator $evaluator,
        private readonly SequenceEvaluator $sequence,
        private readonly BacktestEngine $engine,
        private readonly CapitalSimulator $simulator,
        private readonly PositionAccountant $accountant,
        private readonly \App\Domain\Dataset\Services\CandleResampler $resampler,
    ) {}

    /**
     * Returns null when the strategy has no scope or no candles in the window.
     *
     * `$instrument` overrides the strategy's first scope entry — the single home for the
     * "backtest this strategy on a different instrument" capability the CLI used to assemble
     * itself. UI callers omit it and get the scope default (unchanged behaviour).
     */
    public function run(
        StrategyDefinition $strategy,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Granularity $granularity,
        float $capital,
        CostModel $costs,
        ?string $instrument = null,
    ): ?LabBacktestResult {
        $instrument = strtoupper((string) ($instrument ?? $strategy->instrument_scope[0] ?? ''));
        if ($instrument === '') {
            return null;
        }

        $points = $this->candlePoints($instrument, $from, $to, $granularity);
        if ($points === []) {
            return null;
        }

        // Sequential (discretionary) strategies carry a stored Process and run through the
        // state-machine evaluator; systematic strategies use the flat ruleset. Both emit the same
        // EvaluationReport, so everything below is identical.
        $evaluation = $strategy->process_json
            ? $this->sequence->evaluate(StrategyProcess::fromArray($strategy->process_json), $points, $from, $to)
            : $this->evaluator->evaluate($strategy->name, $instrument, $strategy->ruleset ?? [], $points, $from, $to, $granularity->value);

        $report = $this->engine->run($evaluation, $points);

        $plan = PositionPlan::fromArray($strategy->position_plan);
        $legsByTrade = $plan !== null ? $this->accountant->apply($report, $points, $plan) : [];

        $simulation = $this->simulator->run($report, $capital, $costs, 1.0, $legsByTrade);

        return new LabBacktestResult(
            $report,
            $simulation,
            $this->summarize($report, $simulation),
            $plan,
            $legsByTrade,
            $this->regimeBreakdown($report),
        );
    }

    /**
     * Candle bars for a window, with **1-minute as the single source of truth**: any intraday
     * timeframe (m3/m5/m15/… or a derived 2/4-min) is resampled from the stored 1-min base, so a
     * strategy can run on any timeframe off one dataset. Daily/1-min read directly; if no 1-min is
     * stored for an intraday request, it falls back to reading that timeframe directly (legacy data).
     *
     * @return Bar[]
     */
    private function candlePoints(string $instrument, CarbonImmutable $from, CarbonImmutable $to, Granularity $granularity): array
    {
        // Read through the canonical door: resolve the trader-facing symbol to a canonical
        // Instrument (the repository owns contract resolution — continuous vs spot). An
        // un-onboarded symbol has no canonical series → no candles.
        $canonical = $this->instruments->primaryForUnderlying($instrument);
        if ($canonical === null) {
            return [];
        }
        $read = fn (Granularity $g) => $this->marketData->candles($canonical, new TimeWindow($from, $to, $g))->points;

        $minutes = $granularity->barLengthMinutes();
        if ($granularity === Granularity::M1 || $minutes === null) {
            return $read($granularity); // 1-min base or daily/non-intraday — read as-is
        }

        $base = $read(Granularity::M1);

        return $base !== [] ? $this->resampler->resample($base, $minutes) : $read($granularity);
    }

    public function summarize(BacktestReport $report, SimulationReport $sim): BacktestSummary
    {
        $returns = array_map(fn ($o) => $o->returnPct, $report->outcomes);
        $n = count($returns);
        $wins = array_filter($returns, fn ($r) => $r > 0);
        $grossProfit = array_sum($wins);
        $grossLoss = abs(array_sum(array_filter($returns, fn ($r) => $r < 0)));

        return new BacktestSummary(
            tradeCount: $n,
            winRatePct: $n > 0 ? round(count($wins) / $n * 100, 1) : null,
            profitFactor: $grossLoss > 0.0 ? round($grossProfit / $grossLoss, 2) : null,
            expectancyPct: $report->avgReturnPct,
            netReturnPct: $sim->netReturnPct,
            netMaxDrawdownPct: $sim->netMaxDrawdownPct,
            grossReturnPct: $sim->grossReturnPct,
        );
    }

    /**
     * PF / win-rate / expectancy split by the entry regime each trade carries (Phase 3A §2.5).
     * Derived from the same per-trade gross returns as summarize() — a descriptive cohort split
     * (sample size always carried), never a ranking. Most-traded regime first.
     *
     * @return RegimePerformance[]
     */
    public function regimeBreakdown(BacktestReport $report): array
    {
        $byRegime = [];
        foreach ($report->outcomes as $o) {
            $byRegime[($o->regime ?? Regime::Unknown)->value][] = $o->returnPct;
        }

        $rows = [];
        foreach ($byRegime as $regimeValue => $returns) {
            $n = count($returns);
            $wins = array_filter($returns, fn ($r) => $r > 0);
            $grossProfit = array_sum($wins);
            $grossLoss = abs(array_sum(array_filter($returns, fn ($r) => $r < 0)));

            $rows[] = new RegimePerformance(
                regime: Regime::from($regimeValue),
                tradeCount: $n,
                winRatePct: round(count($wins) / $n * 100, 1),
                profitFactor: $grossLoss > 0.0 ? round($grossProfit / $grossLoss, 2) : null,
                expectancyPct: round(array_sum($returns) / $n, 4),
            );
        }

        usort($rows, fn (RegimePerformance $a, RegimePerformance $b) => [$b->tradeCount, $a->regime->value] <=> [$a->tradeCount, $b->regime->value]);

        return $rows;
    }
}
