<?php

namespace App\Console\Commands;

use App\Domain\Validation\Enums\ForwardTestStatus;
use App\Domain\Validation\Models\ForwardTest;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Keeps deployed forward tests fed (FT-1's hard dependency). For every instrument under an
 * active forward test, pulls a small rolling window of fresh candles via dataset:ingest-candles
 * (SmartAPI Historical), then advances every active test over the new data. Idempotent;
 * per-instrument ingest failures are non-fatal so one bad symbol doesn't stop the rest.
 *
 * This is the "tomorrow's market data arrives → the strategy updates" half of the loop.
 */
class ForwardRefreshFeedCommand extends Command
{
    private const MCX_FUTURES = ['CRUDEOIL', 'NATURALGAS'];

    protected $signature = 'forward:refresh-feed
        {--lookback=3 : Days of candles to (re)fetch up to today}';

    protected $description = 'Ingest fresh candles for active forward tests, then advance them (FT-1).';

    public function handle(): int
    {
        $targets = $this->targets();
        if ($targets->isEmpty()) {
            $this->warn('No active forward tests — nothing to refresh.');

            return self::SUCCESS;
        }

        $to = now()->toDateString();
        $from = now()->subDays(max(1, (int) $this->option('lookback')))->toDateString();
        $ingested = 0;

        foreach ($targets as $t) {
            $params = [
                'symbol' => $t['instrument'],
                '--exchange' => $t['exchange'],
                '--granularity' => $t['granularity'],
                '--from' => $from,
                '--to' => $to,
            ];
            if ($t['frontMonth']) {
                $params['--front-month'] = true;
            }

            $code = $this->callSilently('dataset:ingest-candles', $params);
            if ($code === self::SUCCESS) {
                $ingested++;
                $this->line("✓ {$t['instrument']} {$t['granularity']} refreshed");
            } else {
                $this->warn("✗ {$t['instrument']} {$t['granularity']} — no fresh candles ingested (feed dry or unavailable; skipped)");
            }
        }

        $this->call('forward:advance', ['--all' => true]);

        $this->info("Feed refresh complete — {$ingested}/{$targets->count()} instruments fed, active tests advanced.");

        return self::SUCCESS;
    }

    /**
     * Distinct (instrument, granularity) under active forward tests, with the SmartAPI
     * exchange + front-month flag each needs. Public + side-effect-free for testing.
     *
     * @return Collection<int, array{instrument:string,granularity:string,exchange:string,frontMonth:bool}>
     */
    public function targets(): Collection
    {
        return ForwardTest::query()
            ->where('status', ForwardTestStatus::Active)
            ->get(['instrument', 'granularity'])
            ->map(fn (ForwardTest $t) => [
                'instrument' => strtoupper((string) $t->instrument),
                'granularity' => (string) $t->granularity,
            ])
            ->unique(fn ($t) => $t['instrument'].'|'.$t['granularity'])
            ->map(function (array $t) {
                $isMcx = in_array($t['instrument'], self::MCX_FUTURES, true);

                return $t + [
                    'exchange' => $isMcx ? 'MCX' : 'NSE',
                    'frontMonth' => $isMcx,
                ];
            })
            ->values();
    }
}
