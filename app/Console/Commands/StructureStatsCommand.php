<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Structure\Models\StructureFact;
use Illuminate\Console\Command;

/**
 * Detection statistics (docs/smc-engine-clasic/27 validation phase): fact counts by type × symbol ×
 * timeframe. A fast sanity read on what the engine has produced — before trusting it downstream.
 *
 *   php artisan structure:stats
 *   php artisan structure:stats --symbol=NIFTY
 */
class StructureStatsCommand extends Command
{
    protected $signature = 'structure:stats {--symbol=} {--timeframe=}';

    protected $description = 'Show price-structure fact counts by type, symbol and timeframe.';

    public function handle(): int
    {
        $rows = StructureFact::query()
            ->when($this->option('symbol'), fn ($q) => $q->where('symbol', strtoupper($this->option('symbol'))))
            ->when($this->option('timeframe'), fn ($q) => $q->where('timeframe', $this->option('timeframe')))
            ->selectRaw('symbol, timeframe, fact_type, COUNT(*) as n')
            ->groupBy('symbol', 'timeframe', 'fact_type')
            ->orderBy('symbol')->orderBy('timeframe')->orderBy('fact_type')
            ->get();

        if ($rows->isEmpty()) {
            $this->warn('No structure facts yet. Run: php artisan structure:build <SYMBOL> <TIMEFRAME> --recent=2000');

            return self::SUCCESS;
        }

        $this->table(
            ['Symbol', 'TF', 'Fact type', 'Count'],
            $rows->map(fn ($r) => [$r->symbol, $r->timeframe, $r->fact_type, number_format($r->n)]),
        );
        $this->line('Total facts: <info>'.number_format($rows->sum('n')).'</info>');

        return self::SUCCESS;
    }
}
