<?php

namespace App\Console\Commands;

use App\Domain\Forex\Services\ForexCandleSync;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Sync forex 1-min candles from TwelveData into the `forex_candles` warehouse.
 *
 *   php artisan forex:sync-candles              # incremental (last FOREX_INCREMENTAL_MINUTES)
 *   php artisan forex:sync-candles --days=30    # 30-day backfill
 *   php artisan forex:sync-candles --symbol="XAU/USD"
 *
 * Scheduled every 5 min (free-tier safe). Symbols default to the config watch-set.
 */
class ForexSyncCandlesCommand extends Command
{
    protected $signature = 'forex:sync-candles
        {--symbol=* : Symbol(s) to sync (defaults to config forex.symbols)}
        {--provider= : Provider key (defaults to config forex.provider, e.g. twelvedata|yahoo)}
        {--days= : Backfill this many days (overrides the incremental window)}
        {--minutes= : Incremental window in minutes (default forex.incremental_minutes)}';

    protected $description = 'Sync forex 1-min candles from TwelveData into forex_candles.';

    public function handle(ForexCandleSync $sync): int
    {
        /** @var array<string, string> $map */
        $map = (array) config('forex.symbols', []);
        $symbols = $this->option('symbol') ?: array_keys($map);

        if ($symbols === []) {
            $this->warn('No forex symbols configured (config/forex.php).');

            return self::SUCCESS;
        }

        $provider = $this->option('provider') ?: null;
        $to = CarbonImmutable::now('UTC');
        $days = $this->option('days');
        $minutes = $this->option('minutes');
        $from = $days !== null
            ? $to->subDays((int) $days)
            : $to->subMinutes((int) ($minutes ?? config('forex.incremental_minutes', 15)));

        foreach ($symbols as $symbol) {
            $instrument = $map[$symbol] ?? Str::upper(str_replace('/', '', $symbol));
            $n = $sync->sync($symbol, $instrument, $from, $to, $provider);
            $this->info(sprintf('%s → %s (%s): %d bars', $symbol, $instrument, $provider ?? config('forex.provider'), $n));
        }

        return self::SUCCESS;
    }
}
