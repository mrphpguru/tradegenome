<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Identity\Services\FuturesIdentityRegistrar;
use App\Domain\MarketData\Services\ContractRollHealth;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Slice 01, step 2 — register per-expiry futures in the identity plane
 * (docs/api-work/SLICE-01_PER_EXPIRY_FUTURES.md).
 *
 * Idempotent: every write is keyed on a natural identity, so re-running reconciles rather than
 * duplicates. Intended to run daily — as contracts expire and new ones list, the plane follows the
 * scrip master automatically instead of needing a config edit.
 *
 *   php artisan market:seed-futures-identity --dry
 *   php artisan market:seed-futures-identity
 */
class SeedFuturesIdentityCommand extends Command
{
    protected $signature = 'market:seed-futures-identity
        {--dry : Do the work, report it, then roll back}
        {--as-of= : Resolve contracts as of this date (default today) — the same as-of discipline services use}
        {--no-policies : Register identity only; never create collection policies (used by the scheduled run)}';

    protected $description = 'Register per-expiry futures (assets, products, instruments, capabilities, provider mappings) from the scrip master.';

    public function handle(FuturesIdentityRegistrar $registrar): int
    {
        $asOf = $this->option('as-of')
            ? CarbonImmutable::parse((string) $this->option('as-of'))
            : CarbonImmutable::now();

        $dry = (bool) $this->option('dry');

        $this->info(sprintf('Registering futures identity as of %s%s', $asOf->toDateString(), $dry ? ' (DRY RUN — will roll back)' : ''));

        $counts = $registrar->register($asOf, $dry, ! $this->option('no-policies'));

        $this->table(
            ['Entity', 'Created'],
            collect($counts)->map(fn ($n, $k) => [$k, number_format($n)])->values()->all()
        );

        if (($counts['conflicts'] ?? 0) > 0) {
            $this->warn(sprintf(
                '%d provider token(s) are already mapped to a different instrument and were skipped — see the log. '
                .'This usually means an older bootstrap claimed a contract token for a derived series; resolve which instrument owns it.',
                $counts['conflicts']
            ));
        }

        if ($counts['skipped'] > 0) {
            $this->warn(sprintf(
                '%d asset(s) had no unexpired contracts in the scrip master — check the import is current.',
                $counts['skipped']
            ));
        }

        $dry && $this->comment('Dry run: everything above was rolled back.');
        if (! $dry) {
            // the Feed Guard checks this job ran each weekday (ContractRollHealth)
            Cache::put(ContractRollHealth::LAST_RUN,
                ['at' => now('UTC')->toIso8601ZuluString(), 'counts' => $counts], 7 * 86400);
        }

        return self::SUCCESS;
    }
}
