<?php

namespace App\Console\Commands;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\LabBacktestService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Backtests a strategy into realized trade outcomes (return %, MFE, MAE) over real candles.
 *
 * A **thin client** over {@see LabBacktestService} — the single canonical backtest pipeline
 * shared with the Strategy Lab UI. It does NOT assemble its own evaluator/engine/candle path
 * (that divergence was Product Validation Finding #1): the service alone selects the evaluator
 * (legacy ruleset vs Process/SequenceEvaluator) from the strategy, so the CLI and UI execute
 * every strategy — systematic, Process, or sequential — identically.
 */
class StrategyBacktestCommand extends Command
{
    protected $signature = 'strategy:backtest
        {strategy : Strategy definition name or id}
        {--instrument= : Instrument (default: first in the strategy scope)}
        {--from= : Window start Y-m-d (default 30 days ago)}
        {--to= : End date Y-m-d (default today)}
        {--granularity=m1 : Candle granularity (m1|m5|m15|h1|d1)}
        {--trades : List individual trade outcomes}';

    protected $description = 'Backtest a strategy into realized trade outcomes over real candles (via the canonical LabBacktestService).';

    public function handle(LabBacktestService $service): int
    {
        $strategy = StrategyDefinition::query()
            ->where('name', $this->argument('strategy'))
            ->orWhere('id', is_numeric($this->argument('strategy')) ? (int) $this->argument('strategy') : 0)
            ->first();
        if ($strategy === null) {
            $this->error("Strategy [{$this->argument('strategy')}] not found.");

            return self::FAILURE;
        }

        $instrument = $this->option('instrument') ?: ($strategy->instrument_scope[0] ?? null);
        if ($instrument === null || $instrument === '') {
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

        // Single canonical pipeline: the service resolves candles AND selects the evaluator.
        $result = $service->run($strategy, $from, $to, $granularity, 100000.0, new CostModel, strtoupper((string) $instrument));

        if ($result === null) {
            $this->warn("No candles for {$instrument} {$granularity->value} in window — is it collected? A live bars collection policy (Market data → Onboard) keeps it current; history: market:backfill-history --instrument={$instrument}.");

            return self::SUCCESS;
        }

        $report = $result->report;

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
