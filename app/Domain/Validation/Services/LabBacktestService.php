<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\BacktestReport;
use App\Domain\Validation\DTOs\BacktestSummary;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\DTOs\LabBacktestResult;
use App\Domain\Validation\DTOs\SimulationReport;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Position\PositionPlan;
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
    private const MCX_FUTURES = ['CRUDEOIL', 'NATURALGAS'];

    public function __construct(
        private readonly DatasetGateway $gateway,
        private readonly StrategyEvaluator $evaluator,
        private readonly BacktestEngine $engine,
        private readonly CapitalSimulator $simulator,
        private readonly PositionAccountant $accountant,
    ) {}

    /** Returns null when the strategy has no scope or no candles in the window. */
    public function run(
        StrategyDefinition $strategy,
        CarbonImmutable $from,
        CarbonImmutable $to,
        Granularity $granularity,
        float $capital,
        CostModel $costs,
    ): ?LabBacktestResult {
        $instrument = strtoupper((string) ($strategy->instrument_scope[0] ?? ''));
        if ($instrument === '') {
            return null;
        }

        $series = $this->gateway->read(new DatasetQuery(
            kind: DatasetKind::Candle,
            instrument: $instrument,
            window: new TimeWindow($from, $to, $granularity),
            source: DataSource::SmartApiHistorical,
            contractExpiry: in_array($instrument, self::MCX_FUTURES, true) ? 'front' : '',
        ));
        if ($series->isEmpty()) {
            return null;
        }

        $evaluation = $this->evaluator->evaluate($strategy->name, $instrument, $strategy->ruleset ?? [], $series->points, $from, $to, $granularity->value);
        $report = $this->engine->run($evaluation, $series->points);

        $plan = PositionPlan::fromArray($strategy->position_plan);
        $legsByTrade = $plan !== null ? $this->accountant->apply($report, $series->points, $plan) : [];

        $simulation = $this->simulator->run($report, $capital, $costs, 1.0, $legsByTrade);

        return new LabBacktestResult($report, $simulation, $this->summarize($report, $simulation), $plan, $legsByTrade);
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
}
