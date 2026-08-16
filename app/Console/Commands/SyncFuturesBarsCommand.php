<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Services\InstrumentBarSync;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Slice 01, step 3 — sync per-expiry futures bars into `instrument_bars`.
 *
 * Reads collection policy; there is no instrument list in this command. Adding or dropping a
 * contract is a data change, and a contract roll needs nothing at all because policy is scoped to
 * the product.
 *
 *   php artisan futures:sync-bars --dry
 *   php artisan futures:sync-bars
 */
class SyncFuturesBarsCommand extends Command
{
    protected $signature = 'futures:sync-bars
        {--dry : Fetch and report, but write nothing}
        {--as-of= : Sync up to this instant (UTC) instead of now}
        {--force : Sweep every live policy now, ignoring its cadence}';

    protected $description = 'Sync per-expiry futures bars from the provider into instrument_bars (policy-driven).';

    public function handle(InstrumentBarSync $sync): int
    {
        $asOf = $this->option('as-of')
            ? CarbonImmutable::parse((string) $this->option('as-of'), 'UTC')
            : CarbonImmutable::now('UTC');

        $dry = (bool) $this->option('dry');

        $result = $sync->sync($asOf, $dry, (bool) $this->option('force'));

        $this->info(sprintf(
            'futures:sync-bars — %d instruments, %d bars%s, %d skipped (no bars capability), %d not due, %d failed.',
            $result['instruments'], $result['bars'], $dry ? ' (dry run, nothing written)' : '',
            $result['skipped'], $result['not_due'], $result['failed']
        ));

        // A failure here is per-instrument and already logged; the run still succeeded for the rest.
        // Exit non-zero only if nothing at all could be collected, so a scheduler alert means
        // "the pipeline is down", not "one illiquid contract had no data".
        return $result['instruments'] > 0 || $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
