<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Structure\Detection\CandleAggregator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 1 (F2) — CandleAggregator floors buckets on the IST wall-clock (correct policy), but was
 * being fed the legacy `ts` column, which is IST-labeled-as-if-UTC — so its own
 * ->setTimezone('Asia/Kolkata') step double-shifted, landing buckets 5h30m off. This is left
 * exactly as-is for `ts` (backward compat — nothing reading `ts` today should see a value change),
 * and fixed only for the new `ts_utc` column, fed from the source row's own (correct) `ts_utc`.
 */
class CandleAggregatorTimebaseTest extends TestCase
{
    use RefreshDatabase;

    /** Exercises the RETIRED legacy market_candles pipeline; opt in explicitly so it stays covered. */
    protected function setUp(): void
    {
        parent::setUp();
        config(['marketdata.legacy_candle_writes_enabled' => true]);
    }

    public function test_ts_stays_legacy_while_ts_utc_is_correctly_bucketed(): void
    {
        // NSE open: 09:15 IST = 03:45 UTC (verified against real production data, 2026-07-24).
        DB::table('market_candles')->insert([
            'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
            'granularity' => 'm1', 'contract_expiry' => '',
            'ts' => '2026-06-10 09:15:00', 'ts_utc' => '2026-06-10 03:45:00',
            'open' => 100, 'high' => 105, 'low' => 99, 'close' => 103, 'volume' => 10, 'oi' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $written = app(CandleAggregator::class)->aggregate('NIFTY', 'h1');

        $this->assertSame(1, $written);
        $row = DB::table('market_candles')->where('granularity', 'h1')->first();

        // Legacy path (unchanged): 09:15 misread as UTC → +5:30 "IST" → floor h1 → -5:30 back.
        $this->assertSame('2026-06-10 08:30:00', $row->ts);
        // Correct path: 03:45 UTC → true IST 09:15 → floor h1 to 09:00 IST → 03:30 UTC.
        $this->assertSame('2026-06-10 03:30:00', $row->ts_utc);
    }

    public function test_ts_utc_stays_null_when_source_row_has_no_ts_utc(): void
    {
        // A row that predates the backfill (or a writer that hasn't been fixed yet) — must not
        // crash or fabricate a value.
        DB::table('market_candles')->insert([
            'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
            'granularity' => 'm1', 'contract_expiry' => '',
            'ts' => '2026-06-10 09:15:00', 'ts_utc' => null,
            'open' => 100, 'high' => 105, 'low' => 99, 'close' => 103, 'volume' => 10, 'oi' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        app(CandleAggregator::class)->aggregate('NIFTY', 'h1');

        $row = DB::table('market_candles')->where('granularity', 'h1')->first();
        $this->assertNull($row->ts_utc);
    }
}
