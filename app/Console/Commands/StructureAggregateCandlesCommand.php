<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Structure\Detection\CandleAggregator;
use Illuminate\Console\Command;

/**
 * Rolls m1 warehouse candles up into the higher timeframes the Price Structure engine reads.
 * Idempotent — safe to re-run; existing buckets are updated in place.
 *
 *   php artisan structure:aggregate NIFTY
 *   php artisan structure:aggregate NIFTY --timeframes=m15,h1
 */
class StructureAggregateCandlesCommand extends Command
{
    protected $signature = 'structure:aggregate
        {symbol : underlying, e.g. NIFTY}
        {--timeframes= : comma list (default m15,h1,h4,d1)}
        {--from=} {--to=}';

    protected $description = 'Aggregate m1 candles into m15/h1/h4/d1 for the price-structure engine.';

    public function handle(CandleAggregator $aggregator): int
    {
        $symbol = strtoupper($this->argument('symbol'));
        $targets = $this->option('timeframes')
            ? array_map('trim', explode(',', $this->option('timeframes')))
            : ['m5', 'm15', 'h1', 'h4', 'd1'];

        $rows = [];
        foreach ($targets as $tf) {
            $n = $aggregator->aggregate($symbol, $tf, $this->option('from'), $this->option('to'));
            $rows[] = [$tf, number_format($n)];
        }

        $this->table(['Timeframe', 'Bars'], $rows);

        return self::SUCCESS;
    }
}
