<?php

namespace App\Console\Commands;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\SignalExplorer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Phase A2 — Signal Explorer. Counts a strategy's ENTRY signals over a window from real
 * candles (read via DatasetGateway only). No trades, no PnL — validates the DSL +
 * IndicatorEngine before the StrategyEvaluator/backtest is built.
 */
class StrategySignalsCommand extends Command
{
    private const MCX_FUTURES = ['CRUDEOIL', 'NATURALGAS'];

    protected $signature = 'strategy:signals
        {strategy : Strategy definition name or id}
        {--instrument= : Instrument (default: first in the strategy scope)}
        {--from= : Window start Y-m-d (default 30 days ago)}
        {--to= : Window end Y-m-d (default today)}
        {--granularity=m1 : Candle granularity (m1|m5|m15|h1|d1)}';

    protected $description = 'Explore a strategy\'s entry signals over real candles (Validation Phase A2).';

    public function handle(SignalExplorer $explorer, DatasetGateway $gateway): int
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
            $this->warn("No candles for {$instrument} {$granularity->value} in window — is it collected? A live bars collection policy (Market data → Onboard) keeps it current; history: market:backfill-history --instrument={$instrument}.");

            return self::SUCCESS;
        }

        $report = $explorer->explore($strategy->name, $instrument, $strategy->ruleset ?? [], $series->points, $from, $to, $granularity->value);

        $this->newLine();
        $this->line("Strategy:        {$report->strategy}");
        $this->line("Instrument:      {$report->instrument}");
        $this->line("Window:          {$report->from->toDateString()} → {$report->to->toDateString()} ({$report->granularity})");
        $this->line("Bars scanned:    {$report->barsScanned}");
        $this->line("Signals:         {$report->signalCount}");
        $this->line("Signals / month: {$report->signalsPerMonth}");
        $this->line('First signal:    '.($report->firstSignal?->toDateTimeString() ?? '—'));
        $this->line('Last signal:     '.($report->lastSignal?->toDateTimeString() ?? '—'));

        return self::SUCCESS;
    }
}
