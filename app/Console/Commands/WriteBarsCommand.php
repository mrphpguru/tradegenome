<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Services\CoinDcxBarIngest;
use Illuminate\Console\Command;

/**
 * The one door for a Python job to put bars into instrument_bars (SC-1: Python writes through Laravel): a JSONL file of
 * standard bar records (contracts/market_record.schema.json) goes through BarWriter, and a JSON summary comes back on
 * stdout — inserted / updated per instrument, and every conflicting minute (the stored copy stands; never overwritten).
 *
 *     php artisan marketdata:write-bars FILE
 */
class WriteBarsCommand extends Command
{
    protected $signature = 'marketdata:write-bars {file : JSONL of standard bar records}';

    protected $description = 'Write standard bar records into instrument_bars through BarWriter; JSON summary on stdout';

    public function handle(CoinDcxBarIngest $ingest): int
    {
        $summary = ['instruments' => [], 'conflicts' => []];
        foreach ($ingest->records((string) $this->argument('file')) as $id => $result) {
            $summary['instruments'][$id] = ['inserted' => $result->counts->inserted, 'updated' => $result->counts->updated];
            foreach ($result->conflicts as $c) {
                $summary['conflicts'][] = ['instrument_id' => $c->instrumentId, 'granularity' => $c->granularity,
                    'ts_utc' => $c->tsUtc, 'field' => $c->field, 'stored' => $c->existing, 'offered' => $c->incoming];
            }
        }
        $this->line(json_encode($summary));

        return self::SUCCESS;
    }
}
