<?php

namespace Tests\Feature\Domain\Dataset;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 1 (F2) — the round-trip test the audit called out as missing ("the absence of that test
 * is why F2 survived"). Proves the STRUCTURAL property that makes `ts_utc` safe where `ts` isn't:
 * `ts` is a `TIMESTAMP`, which MySQL re-interprets per the CONNECTION's session `time_zone` on
 * every read/write — exactly the mechanism that shifted candles +5:30 when `db:pull` connected
 * from a box with a different session timezone than prod. `ts_utc` is a `DATETIME`, which MySQL
 * always stores/reads as the literal value, with no session-timezone reinterpretation — so it
 * cannot suffer this class of bug, structurally, regardless of what timezone db:pull's connection
 * happens to be in.
 *
 * MySQL-only (the bug is a MySQL TIMESTAMP behavior; SQLite, used elsewhere in this suite, has no
 * equivalent session-timezone semantics to reproduce it against) — skips cleanly elsewhere.
 */
class MarketCandlesTimezoneRoundTripTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires a real MySQL connection — TIMESTAMP session-timezone reinterpretation has no SQLite equivalent.');
        }
    }

    public function test_ts_utc_is_immune_to_session_timezone_while_legacy_ts_is_not(): void
    {
        DB::table('market_candles')->insert([
            'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
            'granularity' => 'm1', 'contract_expiry' => '',
            'ts' => '2026-06-10 09:15:00', 'ts_utc' => '2026-06-10 03:45:00',
            'open' => 100, 'high' => 105, 'low' => 99, 'close' => 103, 'volume' => 10, 'oi' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Read back under the session timezone this app/connection actually runs under (matches
        // prod: SYSTEM, i.e. UTC).
        $underSystemTz = DB::table('market_candles')->where('instrument', 'NIFTY')->first();

        // Simulate a `db:pull` target box whose MySQL session timezone differs from prod's — the
        // exact scenario that produced the +5:30 shift (audit F2, verified live: prod NIFTY m1
        // 09:15→15:30 vs local 14:37→20:59 after a plain db:pull).
        DB::statement("SET SESSION time_zone = '+05:30'");
        $underIstTz = DB::table('market_candles')->where('instrument', 'NIFTY')->first();
        DB::statement("SET SESSION time_zone = '+00:00'");

        // `ts_utc` (DATETIME) — byte-identical no matter the session timezone. This is the
        // property that makes it safe to sync across environments.
        $this->assertSame($underSystemTz->ts_utc, $underIstTz->ts_utc);

        // `ts` (TIMESTAMP) — DOES shift with session timezone. Documented here deliberately: this
        // assertion should keep passing until `ts` is migrated to DATETIME and reads cut over
        // (a later phase) — if it ever starts failing, `ts`'s column type changed and this test
        // (and the backfill's -5:30 transform) need re-deriving, not silently updating.
        $this->assertNotSame($underSystemTz->ts, $underIstTz->ts);
    }
}
