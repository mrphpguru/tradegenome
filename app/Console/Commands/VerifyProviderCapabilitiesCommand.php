<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Records the complete provider capability matrix — every row established by direct probe.
 *
 * Before this, most rows carried `is_verified = 0`, which the router treats exactly like supported.
 * So "we never checked" and "we confirmed it works" were indistinguishable in the one place the
 * distinction matters. Two of those unchecked rows were wrong, and one of them — Kotak `depth` —
 * had been silently costing every option bid/ask on NIFTY, BANKNIFTY and SENSEX.
 *
 * A COMMAND rather than a migration for the same reason instrument onboarding is: this is
 * deployment reference data, and seeding it from a migration writes it into every environment
 * including the test database, where fixtures legitimately declare their own capabilities.
 *
 * `depth` means a book WITH SIZES. Fyers returns top-of-book bid/ask and no quantities, which is
 * useful but is not a book; it is recorded unsupported for `depth` with the distinction preserved
 * in the note rather than blurred into a half-truth.
 */
class VerifyProviderCapabilitiesCommand extends Command
{
    protected $signature = 'marketdata:verify-provider-capabilities {--dry : show the matrix without writing}';

    protected $description = 'Record the probe-verified capability matrix for every provider (no UNKNOWN left)';

    /** [provider, fact_type, venue, supported, note] — venue '*' unless the answer differs by venue. */
    private const MATRIX = [
        // SmartAPI — the most complete source, and the reason it is also the most rate-limited.
        ['smartapi', 'bars', '*', true, 'historical candles; certified NIFTY/BANKNIFTY/CRUDEOIL/SENSEX'],
        ['smartapi', 'quotes', '*', true, 'live LTP via getMarketData'],
        ['smartapi', 'open_interest', '*', true, 'oi on quotes and chain legs'],
        ['smartapi', 'depth', '*', true, 'best-5 with sizes; 34,870 instrument_quotes rows, zero null depth'],
        ['smartapi', 'option_chain', '*', true, '51,449 captures'],
        ['smartapi', 'settlement', '*', false, 'no settlement endpoint'],

        // Kotak — no history, but a full live book.
        ['kotak', 'bars', '*', false, 'no historical candle time-series API (KN-1); live only'],
        ['kotak', 'quotes', '*', true, 'live LTP via /quotes quote_type=all'],
        ['kotak', 'open_interest', '*', true, 'open_int on quotes'],
        ['kotak', 'depth', '*', true, 'best-5 with sizes + circuit band in the SAME `all` response; verified live 2026-08-07 on NIFTY/BANKNIFTY/SENSEX option tokens'],
        ['kotak', 'option_chain', '*', true, '86,682 captures'],
        ['kotak', 'settlement', '*', false, 'no settlement endpoint'],

        // Fyers — history, and a chain carrying OI change, but no sized book.
        ['fyers', 'bars', '*', true, 'historical candles; unattended daily login verified 2026-08-07'],
        ['fyers', 'quotes', '*', true, 'ltp via option chain and spot strategy'],
        ['fyers', 'open_interest', '*', true, 'oi, prev_oi and oich (OI change) on chain rows'],
        ['fyers', 'depth', '*', false, 'top-of-book bid/ask but NO sizes and no book array — bid/ask comes through option_chain, a sized book does not'],
        ['fyers', 'option_chain', '*', true, 'optionChain endpoint; probed live 2026-08-07'],
        ['fyers', 'settlement', '*', false, 'no settlement endpoint'],

        // Twelve Data — a global bar vendor and nothing more.
        ['twelvedata', 'bars', '*', true, 'time_series; certified forex/US equity/crypto 2026-08-06'],
        ['twelvedata', 'quotes', '*', true, '/quote returns OHLC+volume; verified 2026-08-07'],
        ['twelvedata', 'open_interest', '*', false, 'no OI on any endpoint'],
        ['twelvedata', 'depth', '*', false, '/quote carries no bid/ask and no book; verified 2026-08-07'],
        ['twelvedata', 'option_chain', '*', false, 'no option chain endpoint in use'],
        ['twelvedata', 'settlement', '*', false, 'not applicable'],

        // Bhavcopy — an exchange file drop, not a feed.
        ['bhavcopy', 'bars', '*', false, 'daily settlement file, not wired as a candle adapter'],
        ['bhavcopy', 'quotes', '*', false, 'end-of-day file; no live quote'],
        ['bhavcopy', 'open_interest', '*', true, 'OI present in the NSE/BSE settlement file'],
        ['bhavcopy', 'depth', '*', false, 'no book in a settlement file'],
        ['bhavcopy', 'option_chain', '*', false, 'not a chain source'],

        // CSV — our own file drop, deterministic by construction.
        ['csv', 'bars', '*', true, 'local file drop; deterministic'],
        ['csv', 'quotes', '*', false, 'file drop has no live quote'],
        ['csv', 'open_interest', '*', false, 'not supplied'],
        ['csv', 'depth', '*', false, 'not supplied'],
        ['csv', 'option_chain', '*', false, 'not a chain source'],
        ['csv', 'settlement', '*', false, 'not a settlement source'],
    ];

    /** Venue-specific answers, applied after the '*' rows so they win. */
    private const VENUE_EXCEPTIONS = [
        ['bhavcopy', 'settlement', 'NSE', true], ['bhavcopy', 'settlement', 'BSE', true],
        ['bhavcopy', 'settlement', 'MCX', false],
        ['twelvedata', 'bars', 'NSE', false], ['twelvedata', 'bars', 'BSE', false],
        ['twelvedata', 'bars', 'MCX', false],
    ];

    public function handle(): int
    {
        $now = now();
        $dry = (bool) $this->option('dry');

        foreach (self::MATRIX as [$provider, $fact, $venue, $supported, $note]) {
            if (! $dry) {
                DB::table('provider_capabilities')->updateOrInsert(
                    ['provider' => $provider, 'fact_type' => $fact, 'venue_code' => $venue],
                    ['is_supported' => $supported, 'is_verified' => true, 'notes' => $note,
                        'created_at' => $now, 'updated_at' => $now],
                );
            }

            $this->line(sprintf('  %-11s %-14s %-4s %s', $provider, $fact, $venue,
                $supported ? 'SUPPORTED' : 'UNSUPPORTED'));
        }

        foreach (self::VENUE_EXCEPTIONS as [$provider, $fact, $venue, $supported]) {
            if (! $dry) {
                DB::table('provider_capabilities')->updateOrInsert(
                    ['provider' => $provider, 'fact_type' => $fact, 'venue_code' => $venue],
                    ['is_supported' => $supported, 'is_verified' => true, 'updated_at' => $now],
                );
            }
        }

        $unverified = $dry ? 0 : DB::table('provider_capabilities')->where('is_verified', false)->count();

        $this->info($dry
            ? 'Dry run — nothing written.'
            : "Capability matrix recorded. Unverified rows remaining: {$unverified}.");

        return self::SUCCESS;
    }
}
