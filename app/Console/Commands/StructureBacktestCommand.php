<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Structure\Detection\BarNormalizer;
use App\Domain\MarketData\Structure\Strategy\FactBacktester;
use App\Domain\MarketData\Structure\Strategy\PlaybookCatalog;
use Illuminate\Console\Command;

/**
 * Backtests a house Playbook on stored price-structure facts (docs/smc-engine-clasic/23, 32, todo
 * Phase A/B). The entry logic scans zero candles — it queries facts as-of each bar; candles are used
 * only to simulate fills. Proves the platform's payoff: a strategy built from facts, backtested.
 *
 *   php artisan structure:backtest bos_fvg_momentum NIFTY m5 --recent=3000
 */
class StructureBacktestCommand extends Command
{
    protected $signature = 'structure:backtest {playbook?} {symbol=NIFTY} {timeframe=m5} {--recent=3000}';

    protected $description = 'Backtest a house Playbook on stored Price Structure facts (zero candle scanning).';

    public function handle(BarNormalizer $normalizer, FactBacktester $backtester): int
    {
        $slug = $this->argument('playbook');
        if ($slug === null) {
            $this->info('Available playbooks:');
            foreach (PlaybookCatalog::all() as $key => $p) {
                $this->line("  <info>{$key}</info> — {$p->name}");
            }

            return self::SUCCESS;
        }

        $strategy = PlaybookCatalog::get($slug);
        if ($strategy === null) {
            $this->error("Unknown playbook '{$slug}'. Run without an argument to list them.");

            return self::FAILURE;
        }

        $symbol = strtoupper($this->argument('symbol'));
        $tf = $this->argument('timeframe');
        $bars = $normalizer->loadRecent($symbol, $tf, (int) $this->option('recent'));
        if ($bars === []) {
            $this->error("No candles for {$symbol} {$tf}. Build facts first: php artisan structure:build {$symbol} {$tf} --recent={$this->option('recent')}");

            return self::FAILURE;
        }

        $t0 = microtime(true);
        $result = $backtester->run($strategy, $symbol, $tf, $bars);
        $s = $result['stats'];

        $this->info("{$strategy->name} · {$symbol} {$tf} · ".number_format(count($bars)).' bars · '.round(microtime(true) - $t0, 2).'s');
        $this->table(['Metric', 'Value'], [
            ['Trades', $s['trades']],
            ['Win rate', $s['win_rate'].'%'],
            ['Net R', $s['net_r']],
            ['Avg R', $s['avg_r']],
            ['Profit factor', $s['profit_factor']],
        ]);
        $this->line('<fg=gray>Entries computed entirely from stored facts — zero candle scanning.</>');

        return self::SUCCESS;
    }
}
