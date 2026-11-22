<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Services\CoinDcxBarIngest;
use Illuminate\Console\Command;

/**
 * The feed worker's completed CoinDCX minutes into instrument_bars, every minute (docs/api-work/14 P3): reads the bus
 * (Redis streams written by bots/tradegenome_sentinel/live/feed_worker.py) from where the last run stopped.
 */
class IngestCoinDcxBusCommand extends Command
{
    protected $signature = 'marketdata:ingest-coindcx-bus';

    protected $description = 'Write the CoinDCX feed worker\'s completed minutes into instrument_bars';

    public function handle(CoinDcxBarIngest $ingest): int
    {
        $cfg = (array) config('database.redis.default');
        $redis = new \Redis;
        $redis->connect((string) ($cfg['host'] ?? '127.0.0.1'), (int) ($cfg['port'] ?? 6379), 5.0);
        if (! empty($cfg['password'])) {
            $redis->auth((string) $cfg['password']);
        }
        foreach ($ingest->fromBus($redis) as $pair => $result) {
            if ($result->counts->inserted > 0 || $result->hasConflicts()) {
                $this->line(sprintf('%s: inserted %d, conflicting %d', $pair, $result->counts->inserted, count($result->conflicts)));
            }
        }

        return self::SUCCESS;
    }
}
