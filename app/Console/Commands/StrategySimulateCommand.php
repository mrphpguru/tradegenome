<?php

namespace App\Console\Commands;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\BacktestEngine;
use App\Domain\Validation\Services\CapitalSimulator;
use App\Domain\Validation\Services\StrategyEvaluator;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * CapitalSimulator — does the strategy make money after realistic costs? Runs the full Mode-A
 * pipeline (evaluate → backtest → simulate) over real candles and prints gross vs net capital,
 * max drawdown, a CAGR-style figure, and the cost-impact breakdown. No forward testing, no UI,
 * no strategy comparison — single strategy, single window.
 */
class StrategySimulateCommand extends Command
{
    private const MCX_FUTURES = ['CRUDEOIL', 'NATURALGAS'];

    protected $signature = 'strategy:simulate
        {strategy : Strategy definition name or id}
        {--instrument= : Instrument (default: first in the strategy scope)}
        {--from= : Window start Y-m-d (default 30 days ago)}
        {--to= : Window end Y-m-d (default today)}
        {--granularity=m1 : Candle granularity (m1|m5|m15|h1|d1)}
        {--capital=100000 : Starting capital (₹)}
        {--fraction=1.0 : Fraction of running capital deployed per trade}
        {--brokerage=20 : Flat brokerage per order (₹)}
        {--exchange-bps=0.5 : Exchange + regulatory fees (bps of turnover)}
        {--stt-bps=1.25 : STT (bps of sell-side notional)}
        {--slippage-bps=1.0 : Assumed slippage per side (bps of turnover)}';

    protected $description = 'Simulate capital growth net of realistic costs for a strategy (Validation Mode A).';

    public function handle(StrategyEvaluator $evaluator, BacktestEngine $engine, CapitalSimulator $simulator, DatasetGateway $gateway): int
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

        $costs = new CostModel(
            brokeragePerOrder: (float) $this->option('brokerage'),
            exchangeFeeBps: (float) $this->option('exchange-bps'),
            sttBps: (float) $this->option('stt-bps'),
            slippageBps: (float) $this->option('slippage-bps'),
        );

        $evaluation = $evaluator->evaluate($strategy->name, $instrument, $strategy->ruleset ?? [], $series->points, $from, $to, $granularity->value);
        $backtest = $engine->run($evaluation, $series->points);
        $report = $simulator->run($backtest, (float) $this->option('capital'), $costs, (float) $this->option('fraction'));

        $this->newLine();
        $this->line("Strategy:        {$report->strategy}  ({$report->instrument} {$report->granularity})");
        $this->line("Window:          {$report->from->toDateString()} → {$report->to->toDateString()}");
        $this->line('Starting capital: ₹'.number_format($report->startingCapital, 2));
        $this->line("Trades:          {$report->tradeCount}");
        $this->newLine();
        $this->line('<fg=cyan>GROSS</> final: ₹'.number_format($report->grossFinalCapital, 2)." ({$report->grossReturnPct}%) · maxDD {$report->grossMaxDrawdownPct}%");
        $this->line('<fg=yellow>NET</>   final: ₹'.number_format($report->netFinalCapital, 2)." ({$report->netReturnPct}%) · maxDD {$report->netMaxDrawdownPct}%".($report->ruin ? '  ⚠ RUIN' : ''));
        $this->line("CAGR-style (net): {$report->netCagrPct}%");
        $this->newLine();
        $this->line('Cost impact:     ₹'.number_format($report->totalCosts(), 2)." total over {$report->tradeCount} trades  ({$report->costDragPct()}% of gross profit)");
        $this->table(
            ['Brokerage', 'Exchange+reg', 'STT', 'Slippage'],
            [[
                '₹'.number_format($report->totalBrokerage, 2),
                '₹'.number_format($report->totalExchangeFees, 2),
                '₹'.number_format($report->totalStt, 2),
                '₹'.number_format($report->totalSlippage, 2),
            ]],
        );
        $this->comment('CAGR-style annualizes a short window — directional, not a forecast. No forward testing / sizing-margin model here.');

        return self::SUCCESS;
    }
}
