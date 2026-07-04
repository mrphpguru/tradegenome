<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Structure\Detection\BarNormalizer;
use App\Domain\MarketData\Structure\Detection\DetectionOrchestrator;
use App\Domain\MarketData\Structure\Models\StructureFact;
use Illuminate\Console\Command;

/**
 * Backfills the Price Structure engine over real warehouse candles (docs/smc-engine-clasic/15, 27
 * Phase 1). Normalizes one (symbol, timeframe) window into a bar stream, runs the detection chain,
 * and appends facts idempotently — reporting runtime, fact count and a per-type breakdown (the
 * validation phase's backfill + perf items).
 *
 *   php artisan structure:build NIFTY m5 --recent=2000
 *   php artisan structure:build NIFTY m5 --from="2026-06-01" --to="2026-06-30"
 */
class StructureBuildCommand extends Command
{
    protected $signature = 'structure:build {symbol} {timeframe} {--recent= : only the most recent N bars} {--from=} {--to=}';

    protected $description = 'Detect and store price-structure facts for a symbol/timeframe from warehouse candles.';

    public function handle(BarNormalizer $normalizer, DetectionOrchestrator $orchestrator): int
    {
        $symbol = strtoupper($this->argument('symbol'));
        $tf = $this->argument('timeframe');

        $t0 = microtime(true);
        $bars = $this->option('recent')
            ? $normalizer->loadRecent($symbol, $tf, (int) $this->option('recent'))
            : $normalizer->load($symbol, $tf, $this->option('from'), $this->option('to'));

        if ($bars === []) {
            $this->error("No candles for {$symbol} {$tf} in that window.");

            return self::FAILURE;
        }

        $this->info(sprintf('Loaded %s bars for %s %s (%s → %s)', number_format(count($bars)), $symbol, $tf, $bars[0]['ts'], end($bars)['ts']));

        $run = $orchestrator->run($symbol, $tf, $bars);
        $seconds = round(microtime(true) - $t0, 2);

        $breakdown = StructureFact::query()
            ->where('symbol', $symbol)->where('timeframe', $tf)
            ->selectRaw('fact_type, COUNT(*) as n')->groupBy('fact_type')->pluck('n', 'fact_type');

        $this->newLine();
        $this->line("Run #{$run->id} · <info>{$run->fact_count}</info> new facts · {$seconds}s");
        $this->table(['Fact type', 'Total in store'], $breakdown->map(fn ($n, $t) => [$t, number_format($n)])->values());

        return self::SUCCESS;
    }
}
