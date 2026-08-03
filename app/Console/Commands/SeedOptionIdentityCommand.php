<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reason-B option identity from historical chain facts.
 *
 *   php artisan market:seed-option-identity --dry
 *   php artisan market:seed-option-identity
 *
 * Does not enable collection. Does not invent instruments from instrument_master alone.
 */
class SeedOptionIdentityCommand extends Command
{
    protected $signature = 'market:seed-option-identity
        {--dry : Do the work, report counts, then roll back}
        {--underlying=* : Limit to one or more underlyings (Reason-B subset)}';

    protected $description = 'Register canonical option instruments from historical option_chain facts (Reason B).';

    public function handle(OptionIdentityRegistrar $registrar): int
    {
        $dry = (bool) $this->option('dry');
        $only = array_values(array_filter((array) $this->option('underlying')));
        $this->info($dry
            ? 'Seeding option identity (DRY RUN — will roll back)…'
            : 'Seeding option identity…');
        if ($only !== []) {
            $this->line('Underlyings: '.implode(', ', array_map('strtoupper', $only)));
        }

        $beforePolicies = (int) DB::table('collection_policies')->where('is_active', true)->count();
        $beforeInstruments = (int) DB::table('instruments')->count();

        $counts = $registrar->register($dry, $only === [] ? null : $only);

        $afterPolicies = (int) DB::table('collection_policies')->where('is_active', true)->count();
        $afterInstruments = (int) DB::table('instruments')->count();

        $this->table(
            ['Metric', 'Count'],
            collect($counts)->map(fn ($n, $k) => [$k, number_format($n)])->values()->all()
        );

        $dabur = DB::table('instruments as i')
            ->leftJoin('underlyings as u', 'u.id', '=', 'i.underlying_id')
            ->where(function ($q) {
                $q->where('u.symbol', 'DABUR')
                    ->orWhere('i.canonical_key', 'like', '%:DABUR:%')
                    ->orWhere('i.symbol', 'like', 'DABUR%');
            })
            ->count();

        $this->line('DABUR instruments (must be 0): '.$dabur);
        $this->line('Active collection_policies before/after: '.$beforePolicies.'/'.$afterPolicies);
        $this->line('instruments before/after: '.$beforeInstruments.'/'.($dry ? $beforeInstruments : $afterInstruments));

        if ($dabur > 0) {
            $this->error('DABUR invariant failed.');

            return self::FAILURE;
        }

        if ($afterPolicies !== $beforePolicies) {
            $this->error('Collection policies must not change during option identity seed.');

            return self::FAILURE;
        }

        $dry && $this->comment('Dry run: everything above was rolled back.');

        return self::SUCCESS;
    }
}
