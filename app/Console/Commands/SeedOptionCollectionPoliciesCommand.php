<?php

namespace App\Console\Commands;

use App\Domain\MarketData\ControlCenter\MarketUniverseService;
use Illuminate\Console\Command;

/**
 * One-time / idempotent cutover: copy config capture.underlyings into collection_policies
 * (fact_type=option_chain) so policies become the runtime master switch.
 */
class SeedOptionCollectionPoliciesCommand extends Command
{
    protected $signature = 'market:seed-option-collection-policies
        {--dry : Report without writing}
        {--sessions=nifty,nse,nse_sa,mcx : Comma list of sessions that stay collecting ON}';

    protected $description = 'Seed option_chain collection_policies from config underlyings (idempotent cutover).';

    public function handle(MarketUniverseService $universe): int
    {
        $sessions = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('sessions')))));

        if ($this->option('dry')) {
            $this->warn('DRY RUN — no writes.');
            foreach ((array) config('marketdata.capture.underlyings', []) as $spec) {
                $on = in_array($spec['session'] ?? '', $sessions, true) ? 'ON' : 'OFF';
                $this->line(sprintf('  %-12s session=%-8s → %s', $spec['name'], $spec['session'] ?? '?', $on));
            }

            return self::SUCCESS;
        }

        $counts = $universe->seedFromCaptureConfig($sessions);
        $this->info(sprintf(
            'option_chain policies: created=%d updated=%d enabled=%d disabled=%d',
            $counts['created'], $counts['updated'], $counts['enabled'], $counts['disabled'],
        ));
        $this->line('Retirement: set MARKETDATA_CAPTURE_LEGACY_CONFIG_FALLBACK=false (default) — zero active policies now means zero collection.');

        return self::SUCCESS;
    }
}
