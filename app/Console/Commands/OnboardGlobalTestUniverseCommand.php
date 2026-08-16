<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Onboards THREE instruments — one forex pair, one US equity, one crypto pair — as the smallest
 * universe that proves the canonical plane is not India-shaped.
 *
 * Three, not three thousand. Twelve Data lists a world catalogue; importing it would fill the
 * identity plane with symbols nobody collects, and TradeGenome stays selective by choice. These
 * three exist to exercise a path, not to start a dataset: each breaks a different assumption the
 * Indian instruments never tested — a venue outside Asia/Kolkata, a market with no expiry, a market
 * with no close, and two asset classes that report no volume at all.
 *
 * A COMMAND rather than a migration, because onboarding an instrument is an operational decision
 * about what this deployment collects, not a change to the shape of the database. A migration would
 * also have authorised collection on every environment that ran it, including the test database.
 *
 * Idempotent: re-running re-asserts the same rows and changes nothing else.
 */
class OnboardGlobalTestUniverseCommand extends Command
{
    protected $signature = 'marketdata:onboard-global-test-universe {--live : also switch collection on}';

    protected $description = 'Onboard the Twelve Data forex / US equity / crypto certification universe';

    /** Venues: an OTC market, a US exchange, a crypto exchange. */
    private const EXCHANGES = [
        ['code' => 'FX', 'kind' => 'otc', 'market_group' => 'global', 'name' => 'Foreign Exchange (OTC)',
            'country' => null, 'timezone' => 'UTC', 'currency' => 'USD'],
        ['code' => 'NASDAQ', 'kind' => 'exchange', 'market_group' => 'us', 'name' => 'Nasdaq Stock Market',
            'country' => 'US', 'timezone' => 'America/New_York', 'currency' => 'USD'],
        ['code' => 'BINANCE', 'kind' => 'exchange', 'market_group' => 'crypto', 'name' => 'Binance',
            'country' => null, 'timezone' => 'UTC', 'currency' => 'USD'],
    ];

    /** Sessions are a venue fact, and two of these three simply do not have one. */
    private const SEGMENTS = [
        ['exchange' => 'FX', 'code' => 'FX_SPOT', 'name' => 'FX Spot', 'kind' => 'spot',
            'is_continuous' => true, 'session_open' => null, 'session_close' => null],
        ['exchange' => 'NASDAQ', 'code' => 'NASDAQ_EQ', 'name' => 'Nasdaq Equity', 'kind' => 'equity',
            'is_continuous' => false, 'session_open' => '09:30:00', 'session_close' => '16:00:00'],
        ['exchange' => 'BINANCE', 'code' => 'BINANCE_SPOT', 'name' => 'Binance Spot', 'kind' => 'spot',
            'is_continuous' => true, 'session_open' => null, 'session_close' => null],
    ];

    /**
     * provider_symbol is what Twelve Data is asked for; provider_segment is its `exchange`
     * parameter, which this vendor keeps SEPARATE from the symbol rather than folded into it.
     * EUR/USD carries no exchange because forex has no venue to name.
     */
    public const INSTRUMENTS = [
        [
            'segment' => 'FX_SPOT', 'kind' => 'spot', 'symbol' => 'EURUSD',
            'canonical_key' => 'FX:EURUSD:SPOT', 'display' => 'EUR/USD',
            'asset_class' => 'fx', 'name' => 'Euro / US Dollar',
            'provider_symbol' => 'EUR/USD', 'provider_segment' => null,
        ],
        [
            'segment' => 'NASDAQ_EQ', 'kind' => 'equity', 'symbol' => 'AAPL',
            'canonical_key' => 'NASDAQ:AAPL:EQ', 'display' => 'Apple Inc.',
            'asset_class' => 'equity', 'name' => 'Apple Inc.',
            'provider_symbol' => 'AAPL', 'provider_segment' => 'NASDAQ',
        ],
        [
            'segment' => 'BINANCE_SPOT', 'kind' => 'spot', 'symbol' => 'BTCUSD',
            'canonical_key' => 'BINANCE:BTCUSD:SPOT', 'display' => 'Bitcoin / US Dollar',
            'asset_class' => 'crypto', 'name' => 'Bitcoin / US Dollar',
            'provider_symbol' => 'BTC/USD', 'provider_segment' => 'Binance',
        ],
    ];

    public function handle(): int
    {
        $now = now();
        $live = (bool) $this->option('live');

        foreach (self::EXCHANGES as $exchange) {
            DB::table('exchanges')->updateOrInsert(
                ['code' => $exchange['code']],
                $exchange + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            );
        }

        foreach (self::SEGMENTS as $segment) {
            DB::table('exchange_segments')->updateOrInsert(
                ['code' => $segment['code']],
                array_diff_key($segment, ['exchange' => null]) + [
                    'exchange_id' => DB::table('exchanges')->where('code', $segment['exchange'])->value('id'),
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                ],
            );
        }

        foreach (self::INSTRUMENTS as $spec) {
            $segmentId = DB::table('exchange_segments')->where('code', $spec['segment'])->value('id');

            DB::table('underlyings')->updateOrInsert(
                ['symbol' => $spec['symbol'], 'exchange_segment_id' => $segmentId],
                ['name' => $spec['name'], 'asset_class' => $spec['asset_class'],
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            );

            DB::table('instruments')->updateOrInsert(
                ['canonical_key' => $spec['canonical_key']],
                ['underlying_id' => DB::table('underlyings')->where('symbol', $spec['symbol'])
                    ->where('exchange_segment_id', $segmentId)->value('id'),
                    'product_id' => null, 'exchange_segment_id' => $segmentId, 'kind' => $spec['kind'],
                    'symbol' => $spec['symbol'], 'display_name' => $spec['display'],
                    'is_active' => true, 'created_at' => $now, 'updated_at' => $now],
            );

            $instrumentId = (int) DB::table('instruments')->where('canonical_key', $spec['canonical_key'])->value('id');

            DB::table('instrument_capabilities')->updateOrInsert(
                ['instrument_id' => $instrumentId, 'capability' => 'bars'], [],
            );

            DB::table('provider_instrument_map')->updateOrInsert(
                ['instrument_id' => $instrumentId, 'provider' => 'twelvedata'],
                ['provider_token' => null, 'provider_symbol' => $spec['provider_symbol'],
                    'provider_segment' => $spec['provider_segment'], 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now],
            );

            // Instrument-scoped: these three have no product behind them and are not meant to grow
            // into a family. Backfill stays off — proving acquisition needs current bars, and a
            // five-year walk would spend the daily credit allowance on a demonstration.
            DB::table('collection_policies')->updateOrInsert(
                ['scope_type' => 'instrument', 'scope_id' => $instrumentId, 'fact_type' => 'bars', 'granularity' => 'm1'],
                ['provider_precedence' => json_encode(['twelvedata']), 'cadence_seconds' => 300,
                    'history_depth_days' => 2, 'is_prospective_only' => false, 'is_active' => true,
                    'live_enabled' => $live, 'backfill_enabled' => false,
                    'created_at' => $now, 'updated_at' => $now],
            );

            $this->line(sprintf('  %-22s #%-4d → %s%s', $spec['canonical_key'], $instrumentId,
                $spec['provider_symbol'],
                $spec['provider_segment'] !== null ? ' @ '.$spec['provider_segment'] : ''));
        }

        $this->info($live
            ? 'Onboarded and collecting.'
            : 'Onboarded. Collection is OFF — re-run with --live to authorise it.');

        return self::SUCCESS;
    }
}
