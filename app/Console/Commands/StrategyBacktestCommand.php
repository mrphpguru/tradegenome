<?php

namespace App\Console\Commands;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\BacktestEngine;
use App\Domain\Validation\Services\StrategyEvaluator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * BacktestEngine — enriches a strategy's completed trades with realized return %, MFE % and
 * MAE % over real candles (read via DatasetGateway only). No PnL/PF/win-rate/expectancy/equity
 * — that is the CapitalSimulator phase. Validates the trade-outcome math before money enters.
 */
class StrategyBacktestCommand extends Command
{
    private const MCX_FUTURES = ['CRUDEOIL', 'NATURALGAS'];

    protected $signature = 'strategy:backtest
        {strategy : Strategy definition name or id}
        {--instrument= : Instrument (default: first in the strategy scope)}
        {--from= : Window start Y-m-d (default 30 days ago)}
        {--to= : Window end Y-m-d (default today)}
        {--granularity=m1 : Candle granularity (m1|m5|m15|h1|d1)}
        {--trades : List individual trade outcomes}';

    protected $description = 'Backtest a strategy into realized trade outcomes (return %, MFE, MAE) over real candles (Validation Mode A).';

    public function handle(StrategyEvaluator $evaluator, BacktestEngine $engine, DatasetGateway $gateway): int
    {
        $strategy = StrategyDefinition::query()
            ->where('name', $this->argument('strategy'))
            ->orWhere('id', is_numeric($this->argument('strategy')) ? (int) $this->argument('strategy') : 0)
            ->first();
        if ($strategy === null) {
            $this->error("Strategy [{$this->argument('strategy')}] not found.");

            return self::FAILURE;
        }

        $instrument = strtoupper((string) ($this->option('instrument') ?: ($strategy->instrument_scope[0] ?? '')));
        if ($instrument === '') {
            $this->error('No instrument given and the strategy has no instrument_scope.');

            return self::FAILURE;
        }

        $granularity = Granularity::tryFrom((string) $this->option('granularity'));
        if ($granularity === null) {
            $this->error("Invalid granularity [{$this->option('granularity')}].");

            return self::FAILURE;
        }

        $to = $this->option('to') ? CarbonImmutable::parse($this->option('to')) : CarbonImmutable::now();
        $from = $this->option('from') ? CarbonImmutable::parse($this->option('from')) : $to->subDays(30);
        $window = new TimeWindow($from, $to, $granularity);

        $series = $gateway->read(new DatasetQuery(
            kind: DatasetKind::Candle,
            instrument: $instrument,
            window: $window,
            source: DataSource::SmartApiHistorical,
            contractExpiry: in_array($instrument, self::MCX_FUTURES, true) ? 'front' : '',
        ));

        if ($series->isEmpty()) {
            $this->warn("No candles for {$instrument} {$granularity->value} in window — ingest first (dataset:ingest-candles).");

            return self::SUCCESS;
        }

        $evaluation = $evaluator->evaluate($strategy->name, $instrument, $strategy->ruleset ?? [], $series->points, $from, $to, $granularity->value);
        $report = $engine->run($evaluation, $series->points);

        $this->newLine();
        $this->line("Strategy:        {$report->strategy}");
        $this->line("Instrument:      {$report->instrument}");
        $this->line("Window:          {$report->from->toDateString()} → {$report->to->toDateString()} ({$report->granularity})");
        $this->line("Bars scanned:    {$report->barsScanned}");
        $this->line("Trades:          {$report->tradeCount}");
        $this->line("Return % /trade: avg {$report->avgReturnPct} · min {$report->minReturnPct} · max {$report->maxReturnPct}");
        $this->line("MFE % (avg):     {$report->avgMfePct}");
        $this->line("MAE % (avg):     {$report->avgMaePct}");
        $this->line("Holding (bars):  avg {$report->avgHoldingBars}");
        $this->comment('Descriptive distributions only — no PF / win rate / expectancy / equity (CapitalSimulator phase).');

        if ($this->option('trades')) {
            $this->newLine();
            $this->table(
                ['Dir', 'Entry', 'In', 'Exit', 'Out', 'Ret%', 'MFE%', 'MAE%', 'Bars', 'Reason'],
                array_map(fn ($o) => [
                    $o->direction->label(),
                    $o->entryAt->toDateTimeString(),
                    number_format($o->entryPrice, 2),
                    $o->exitAt->toDateTimeString(),
                    number_format($o->exitPrice, 2),
                    $o->returnPct,
                    $o->mfePct,
                    $o->maePct,
                    $o->holdingBars,
                    $o->exitReason->label(),
                ], $report->outcomes),
            );
        }

        return self::SUCCESS;
    }
}
