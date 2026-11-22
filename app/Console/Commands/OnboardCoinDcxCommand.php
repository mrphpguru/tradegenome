<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Identity\Models\Instrument;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Onboards CoinDCX as one more venue of the market-data platform (docs/api-work/14 P1, ONE_PRODUCT_PLAN C2): the venue,
 * its perpetual-futures segment, and one underlying + instrument + provider mapping per market Sentinel trades.
 *
 * The markets are read from contracts/venues/coindcx.json — the one file Sentinel's tests also read — so the two sides
 * cannot drift. A command, not a migration, because what a deployment collects is an operational decision (as
 * marketdata:onboard-global-test-universe). Collection policies are written with live and backfill OFF: P1 changes no
 * behaviour; Sentinel keeps reading CoinDCX itself until the feed worker (P2) and the one store (P3) are proven.
 *
 * Idempotent: re-running re-asserts the same rows and changes nothing else.
 */
class OnboardCoinDcxCommand extends Command
{
    protected $signature = 'marketdata:onboard-coindcx';

    protected $description = 'Onboard CoinDCX and its perpetual markets as instruments of the market-data platform (no collection)';

    public const CONTRACT = 'contracts/venues/coindcx.json';

    public function handle(): int
    {
        $spec = json_decode((string) file_get_contents(base_path(self::CONTRACT)), true, flags: JSON_THROW_ON_ERROR);
        $now = now();
        $provider = (string) $spec['provider'];

        DB::table('exchanges')->updateOrInsert(['code' => $spec['venue']['code']],
            $spec['venue'] + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $exchangeId = (int) DB::table('exchanges')->where('code', $spec['venue']['code'])->value('id');

        DB::table('exchange_segments')->updateOrInsert(['code' => $spec['segment']['code']],
            $spec['segment'] + ['exchange_id' => $exchangeId, 'session_open' => null, 'session_close' => null,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        $segmentId = (int) DB::table('exchange_segments')->where('code', $spec['segment']['code'])->value('id');

        foreach ($spec['markets'] as $m) {
            DB::table('underlyings')->updateOrInsert(['symbol' => $m['symbol'], 'exchange_segment_id' => $segmentId],
                ['name' => $m['name'], 'asset_class' => $m['asset_class'], 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now]);
            $underlyingId = (int) DB::table('underlyings')->where('symbol', $m['symbol'])
                ->where('exchange_segment_id', $segmentId)->value('id');

            $key = sprintf('%s:%s:PERP', $spec['venue']['code'], $m['symbol']);
            DB::table('instruments')->updateOrInsert(['canonical_key' => $key],
                ['underlying_id' => $underlyingId, 'product_id' => null, 'exchange_segment_id' => $segmentId,
                    'kind' => Instrument::KIND_PERPETUAL, 'symbol' => $m['symbol'], 'display_name' => $m['name'],
                    'tick_size' => $m['tick'], 'is_active' => true,
                    'metadata_json' => json_encode(['quote_ccy' => $m['quote_ccy'], 'display_decimals' => $m['display_decimals'],
                        'sentinel_key' => $m['key']]),
                    'created_at' => $now, 'updated_at' => $now]);
            $instrumentId = (int) DB::table('instruments')->where('canonical_key', $key)->value('id');

            foreach (['bars', 'quotes'] as $capability) {
                DB::table('instrument_capabilities')->updateOrInsert(['instrument_id' => $instrumentId, 'capability' => $capability], []);
            }
            DB::table('provider_instrument_map')->updateOrInsert(['instrument_id' => $instrumentId, 'provider' => $provider],
                ['provider_token' => null, 'provider_symbol' => $m['pair'], 'provider_segment' => 'futures',
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('collection_policies')->updateOrInsert(
                ['scope_type' => 'instrument', 'scope_id' => $instrumentId, 'fact_type' => 'bars', 'granularity' => 'm1'],
                ['provider_precedence' => json_encode([$provider]), 'cadence_seconds' => 60, 'history_depth_days' => 0,
                    'is_prospective_only' => false, 'is_active' => true, 'live_enabled' => false, 'backfill_enabled' => false,
                    'created_at' => $now, 'updated_at' => $now]);

            $this->line(sprintf('  %-26s #%-6d → %s', $key, $instrumentId, $m['pair']));
        }

        $this->info('CoinDCX onboarded: '.count($spec['markets']).' markets. Collection is OFF (api-work 14 P2 / P3 switch it on).');

        return self::SUCCESS;
    }
}
