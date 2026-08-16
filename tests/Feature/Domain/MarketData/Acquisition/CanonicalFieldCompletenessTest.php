<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\MarketData\Acquisition\Services\InstrumentBarSync;
use App\Domain\MarketData\Support\BookLevels;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Slices 2 and 3 — the last two fields that providers supply and the canonical store was dropping.
 *
 * Both were the same shape of defect: the number arrived, and we wrote NULL over it.
 */
class CanonicalFieldCompletenessTest extends TestCase
{
    use RefreshDatabase;

    private int $instrumentId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['brokerfeed.smartapi' => array_merge((array) config('brokerfeed.smartapi'), [
            'base' => 'https://smartapi.test', 'totp_secret' => 'JBSWY3DPEHPK3PXP',
        ])]);

        $this->instrumentId = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'product_id' => null, 'exchange_segment_id' => 1,
            'kind' => 'future', 'symbol' => 'NIFTY28AUG26FUT', 'canonical_key' => 'NSE:NIFTY:FUT:2026-08-28',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('instrument_capabilities')->insert(['instrument_id' => $this->instrumentId, 'capability' => 'bars']);
        DB::table('provider_instrument_map')->insert([
            'instrument_id' => $this->instrumentId, 'provider' => 'smartapi', 'provider_token' => 'T1',
            'provider_symbol' => 'NIFTY28AUG26FUT', 'provider_segment' => 'NFO',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('collection_policies')->insert([
            'scope_type' => 'instrument', 'scope_id' => $this->instrumentId, 'fact_type' => 'bars',
            'granularity' => 'm1', 'cadence_seconds' => 60, 'history_depth_days' => 30,
            'provider_precedence' => json_encode(['smartapi']), 'is_prospective_only' => false,
            'is_active' => true, 'live_enabled' => true, 'backfill_enabled' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** SLICE 2 — a bar carries the OI observed in its own minute. */
    public function test_a_bar_is_stamped_with_the_open_interest_observed_in_that_minute(): void
    {
        $this->quote('2026-08-07 09:15:00', oi: 4_120_500);
        $this->quote('2026-08-07 09:16:00', oi: 4_155_750);
        $this->fakeCandles([
            ['2026-08-07T14:45:00+05:30', 24000, 24010, 23990, 24005, 100],   // 09:15 UTC
            ['2026-08-07T14:46:00+05:30', 24005, 24020, 24000, 24015, 120],   // 09:16 UTC
        ]);

        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-08-07 09:20', 'UTC'));

        $bars = DB::table('instrument_bars')->where('instrument_id', $this->instrumentId)
            ->orderBy('ts_utc')->get(['ts_utc', 'open_interest']);

        $this->assertCount(2, $bars);
        $this->assertSame(4120500, (int) $bars[0]->open_interest);
        $this->assertSame(4155750, (int) $bars[1]->open_interest);
    }

    /**
     * A minute with no quote keeps NULL. Carrying a neighbour's OI forward would invent an
     * observation, and OI research is exactly where that would be believed.
     */
    public function test_a_minute_with_no_quote_keeps_null_rather_than_borrowing(): void
    {
        $this->quote('2026-08-07 09:15:00', oi: 4_120_500);
        $this->fakeCandles([
            ['2026-08-07T14:45:00+05:30', 24000, 24010, 23990, 24005, 100],
            ['2026-08-07T14:46:00+05:30', 24005, 24020, 24000, 24015, 120],   // no quote for this minute
        ]);

        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-08-07 09:20', 'UTC'));

        $bars = DB::table('instrument_bars')->where('instrument_id', $this->instrumentId)
            ->orderBy('ts_utc')->get(['open_interest']);

        $this->assertSame(4120500, (int) $bars[0]->open_interest);
        $this->assertNull($bars[1]->open_interest);
    }

    /**
     * OI must be present on the FIRST write. BarWriter treats stored-NULL vs incoming-value as a
     * conflict, so a bar written without it could never gain it later — this asserts the ordering
     * that makes the feature work at all.
     */
    public function test_re_syncing_the_same_bar_is_idempotent_and_raises_no_conflict(): void
    {
        $this->quote('2026-08-07 09:15:00', oi: 4_120_500);
        $this->fakeCandles([['2026-08-07T14:45:00+05:30', 24000, 24010, 23990, 24005, 100]]);

        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-08-07 09:20', 'UTC'));
        app(InstrumentBarSync::class)->sync(CarbonImmutable::parse('2026-08-07 09:22', 'UTC'), force: true);

        $rows = DB::table('instrument_bars')->where('instrument_id', $this->instrumentId)->get();

        $this->assertCount(1, $rows, 'the identical bar collapsed rather than duplicating');
        $this->assertSame(4120500, (int) $rows[0]->open_interest);
        $this->assertSame(0, (int) $rows[0]->revision, 'an identical re-write is not a restatement');
    }

    /** SLICE 3 — top of book is flattened into columns, from the same depth we already stored. */
    public function test_the_book_flattens_to_queryable_columns(): void
    {
        $book = BookLevels::topOfBook([
            'buy' => [['price' => 24000.5, 'quantity' => 750], ['price' => 23999.0, 'quantity' => 1200]],
            'sell' => [['price' => 24001.0, 'quantity' => 300], ['price' => 24002.5, 'quantity' => 900]],
        ]);

        $this->assertSame(24000.5, $book['bid']);
        $this->assertSame(750, $book['bid_qty']);
        $this->assertSame(24001.0, $book['ask']);
        $this->assertSame(300, $book['ask_qty']);
    }

    /** The padding rule is shared with option strikes, so it must hold identically here. */
    public function test_padded_levels_never_become_a_zero_price(): void
    {
        $book = BookLevels::topOfBook([
            'buy' => [['price' => 12.5, 'quantity' => 40], ['price' => 0, 'quantity' => 0]],
            'sell' => [['price' => 13.0, 'quantity' => 60], ['price' => 0, 'quantity' => 0]],
        ]);

        $this->assertSame(12.5, $book['bid']);
        $this->assertSame(13.0, $book['ask'], 'a zero padding level must never win the ask');

        $empty = BookLevels::topOfBook(['buy' => [['price' => 0, 'quantity' => 0]], 'sell' => []]);
        $this->assertNull($empty['bid']);
        $this->assertNull($empty['ask']);
        $this->assertNull($empty['ask_qty']);
    }

    /** No book reported at all is absence, not a zero spread. */
    public function test_absent_depth_yields_nulls(): void
    {
        $book = BookLevels::topOfBook(null);

        $this->assertNull($book['bid']);
        $this->assertNull($book['ask']);
        $this->assertNull($book['bid_qty']);
        $this->assertNull($book['ask_qty']);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    private function quote(string $tsUtc, int $oi): void
    {
        DB::table('instrument_quotes')->insert([
            'instrument_id' => $this->instrumentId, 'ts_utc' => $tsUtc, 'provider' => 'smartapi',
            'ltp' => 24005, 'open_interest' => $oi,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param list<array{0:string,1:float,2:float,3:float,4:float,5:int}> $candles */
    private function fakeCandles(array $candles): void
    {
        Http::fake([
            'https://smartapi.test/rest/auth/angelbroking/user/v1/loginByPassword' => Http::response(
                ['status' => true, 'data' => ['jwtToken' => 'jwt']], 200),
            'https://smartapi.test/rest/secure/angelbroking/historical/v1/getCandleData' => Http::response(
                ['status' => true, 'data' => $candles], 200),
        ]);
    }
}
