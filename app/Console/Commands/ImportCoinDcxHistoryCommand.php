<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\DTOs\BarWriteResult;
use App\Domain\MarketData\Acquisition\Services\CoinDcxBarIngest;
use Illuminate\Console\Command;

/**
 * Moves Sentinel's CoinDCX history into instrument_bars (docs/api-work/14 P3), through the one writer. Idempotent.
 *
 * Order matters, and is Sentinel's own: the recorded minutes first (--recordings, exported by
 * `python -m bots.tradegenome_sentinel.live.export_bars FILE`), then the archive (sentinel_raw_candles). Where the archive
 * holds a different copy of a recorded minute, Sentinel shows the recording's; the writer never overwrites a stored bar,
 * so those archive minutes come back as conflicts — expected, listed, and the proof that the precedence held.
 */
class ImportCoinDcxHistoryCommand extends Command
{
    protected $signature = 'marketdata:import-coindcx-history {--recordings= : the exported recorded minutes (JSONL of standard bar records)} {--resolution=1 : the archive resolution to copy, 1 or 15 minutes}';

    protected $description = 'Copy Sentinel\'s CoinDCX 1-minute history (recordings, then archive) into instrument_bars';

    public function handle(CoinDcxBarIngest $ingest): int
    {
        $conflicts = [];
        if ($file = $this->option('recordings')) {
            foreach ($ingest->records($file) as $id => $result) {
                $this->report("recordings #{$id}", $result, $conflicts);
            }
        }
        foreach ($ingest->instruments() as $pair => $instrument) {
            $resolution = (string) $this->option('resolution');
            $result = $ingest->history($pair, $instrument, null, $resolution);
            $this->report("archive {$pair} ({$resolution}m)", $result, $conflicts);
        }
        $path = storage_path('logs/coindcx-import-conflicts.json');
        file_put_contents($path, json_encode($conflicts, JSON_PRETTY_PRINT));
        $this->info('Conflicting minutes (kept as first written, never overwritten): '.count($conflicts).' — listed in '.$path);

        return self::SUCCESS;
    }

    /** @param array<int, array<string, mixed>> $conflicts */
    private function report(string $label, BarWriteResult $result, array &$conflicts): void
    {
        $minutes = [];
        foreach ($result->conflicts as $c) {
            $minutes[$c->instrumentId.' '.$c->tsUtc][] = "{$c->field}: stored {$c->existing}, offered {$c->incoming}";
        }
        foreach ($minutes as $k => $fields) {
            $conflicts[] = ['source' => $label, 'minute' => $k, 'fields' => $fields];
        }
        $this->line(sprintf('  %-28s inserted %8d · updated %7d · conflicting minutes %4d', $label,
            $result->counts->inserted, $result->counts->updated, count($minutes)));
    }
}
