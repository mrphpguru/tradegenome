<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Acquisition\Models\WatchSetEntry;
use App\Domain\MarketData\Identity\Models\Exchange;
use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\Underlying;
use App\Domain\MarketData\Identity\Services\InstrumentRegistry;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Provider\Services\ProviderInstrumentResolver;
use Illuminate\Console\Command;

/**
 * Onboard an instrument into the collection platform — by CONFIGURATION, not code. Ensures the
 * identity hierarchy (exchange → segment → underlying → instrument), maps the provider token, and
 * adds the watch_set rows. Collection itself is a collection policy (Market data → Onboard); history comes from
 * `market:backfill-history`.
 *
 * Example — add Gold:
 *   php artisan watch:onboard GOLD --exchange=MCX --segment=MCX_FUT --kind=continuous_future
 *     --asset=commodity --timeframes=m1,d1 --provider=smartapi --years=5 --master=GOLD
 */
class WatchOnboardCommand extends Command
{
    protected $signature = 'watch:onboard
        {underlying : Canonical underlying symbol, e.g. GOLD}
        {--exchange=NSE : Exchange code}
        {--segment=NSE_IDX : Exchange segment code}
        {--kind=index : Instrument kind (index|continuous_future|equity|spot)}
        {--asset=index : Asset class (index|commodity|equity|currency|crypto)}
        {--timeframes=m1,d1 : Comma-separated timeframes to collect}
        {--provider=smartapi : Provider key for these series}
        {--years=5 : Historical backfill depth}
        {--master= : InstrumentMaster name to map the provider token from (default: underlying)}
        {--priority=100 : Sync priority (lower first)}';

    protected $description = 'Onboard an instrument (identity + provider mapping + watch_set) by configuration.';

    public function handle(InstrumentRegistry $registry, ProviderInstrumentResolver $tokens): int
    {
        $underlyingSymbol = strtoupper((string) $this->argument('underlying'));
        $kind = (string) $this->option('kind');
        $segmentCode = strtoupper((string) $this->option('segment'));
        $provider = (string) $this->option('provider');

        $exchange = Exchange::firstOrCreate(['code' => strtoupper((string) $this->option('exchange'))], ['name' => strtoupper((string) $this->option('exchange'))]);
        $segment = ExchangeSegment::firstOrCreate(
            ['code' => $segmentCode],
            ['exchange_id' => $exchange->id, 'name' => $segmentCode, 'kind' => $this->option('asset') === 'commodity' ? 'futures' : 'index'],
        );
        $underlying = Underlying::firstOrCreate(
            ['exchange_segment_id' => $segment->id, 'symbol' => $underlyingSymbol],
            ['asset_class' => (string) $this->option('asset')],
        );

        $instrument = $registry->ensure($registry->canonicalKey($segmentCode, $underlyingSymbol, $kind), [
            'underlying_id' => $underlying->id,
            'exchange_segment_id' => $segment->id,
            'kind' => $kind,
            'symbol' => $kind === Instrument::KIND_CONTINUOUS_FUTURE ? $underlyingSymbol.'!1' : $underlyingSymbol,
            'roll_rule' => $kind === Instrument::KIND_CONTINUOUS_FUTURE ? 'provider_native' : null,
        ]);
        $this->line("instrument: {$instrument->canonical_key} (#{$instrument->id})");

        // Best-effort provider token mapping (active front-month for futures, else exact/underlying).
        // Never overwrite an existing mapping — re-running onboard is safe.
        if ($tokens->tokenFor($instrument, $provider) !== null) {
            $this->line("  token already mapped for {$provider} — left as-is");

            return $this->writeWatchSet($instrument, $provider, $underlyingSymbol);
        }
        $masterName = strtoupper((string) ($this->option('master') ?: $underlyingSymbol));
        $exchange = strtoupper((string) $this->option('exchange'));
        $row = InstrumentMaster::query()->where('source', $provider)->where('name', $masterName)
            ->when(
                $kind === Instrument::KIND_CONTINUOUS_FUTURE || $kind === Instrument::KIND_FUTURE,
                // futures: the active (front) dated contract
                fn ($q) => $q->whereIn('instrument_type', ['FUTCOM', 'FUTIDX', 'FUTSTK'])
                    ->whereNotNull('expiry_date')->whereDate('expiry_date', '>=', now()->toDateString())->orderBy('expiry_date'),
                // index/spot/equity: the dateless row on this exchange (generic — never an option/future)
                fn ($q) => $q->whereNull('expiry_date')->where('exchange', $exchange),
            )
            ->first();
        if ($row !== null) {
            $tokens->map($instrument, $provider, (string) $row->instrument_token, ['provider_symbol' => $row->symbol, 'provider_segment' => $row->exchange, 'last_verified_at' => now()]);
            $this->line("  mapped {$provider}:{$row->instrument_token} ({$row->symbol})");
        } else {
            $this->warn("  no {$provider} scrip for {$masterName} — run instruments:sync, then re-onboard to map the token.");
        }

        return $this->writeWatchSet($instrument, $provider, $underlyingSymbol);
    }

    private function writeWatchSet(Instrument $instrument, string $provider, string $underlyingSymbol): int
    {
        foreach (array_filter(array_map('trim', explode(',', (string) $this->option('timeframes')))) as $tf) {
            WatchSetEntry::updateOrCreate(
                ['instrument_id' => $instrument->id, 'timeframe' => $tf, 'provider' => $provider],
                ['history_years' => (int) $this->option('years'), 'priority' => (int) $this->option('priority'), 'is_active' => true],
            );
            $this->line("  watch_set: {$underlyingSymbol} {$tf} via {$provider} (history {$this->option('years')}y)");
        }

        $this->info("Onboarded {$underlyingSymbol}. Collect it with a collection policy (Market data → Onboard); history: php artisan market:backfill-history --instrument={$underlyingSymbol}.");

        return self::SUCCESS;
    }
}
