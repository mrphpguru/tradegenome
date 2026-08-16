<?php

namespace Tests\Feature\Domain\MarketData\PointInTime;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\PointInTime\PointInTimeMarketData;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 3 Slice 3 — the point-in-time market data service.
 *
 * Every test here is a look-ahead test. The service is only worth having if it cannot be made to
 * answer with something that did not exist yet, so that is what gets attacked: future bars, future
 * boards, expired contracts, stale prints, and legs priced from different instants.
 */
class PointInTimeMarketDataTest extends TestCase
{
    use RefreshDatabase;

    private PointInTimeMarketData $service;

    private int $underlyingId;

    private Instrument $index;

    protected function setUp(): void
    {
        parent::setUp();

        config(['marketdata.dataset.legacy_candle_mode' => false]);
        $this->service = app(PointInTimeMarketData::class);

        $this->underlyingId = DB::table('underlyings')->insertGetId([
            'exchange_segment_id' => 1, 'symbol' => 'NIFTY', 'name' => 'NIFTY',
            'asset_class' => 'index', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->index = $this->instrument('NIFTY', Instrument::KIND_INDEX, 'NSE:NIFTY:INDEX');
    }

    /** The core guarantee: a bar after the instant is invisible, however wide the window asked. */
    public function test_bars_after_the_as_of_instant_are_never_returned(): void
    {
        $this->bar($this->index->id, '2026-08-06 09:15:00', 100);
        $this->bar($this->index->id, '2026-08-06 09:16:00', 101);
        $this->bar($this->index->id, '2026-08-06 09:17:00', 102);   // the future

        $bars = $this->service->bars(
            $this->index,
            Granularity::M1,
            $this->window('2026-08-06 09:00:00', '2026-08-06 23:59:00'),
            CarbonImmutable::parse('2026-08-06 09:16:00', 'UTC'),
        );

        $this->assertCount(2, $bars);
        $this->assertSame(101.0, $bars[1]->close);
    }

    /** A window entirely in the future yields nothing rather than throwing. */
    public function test_a_window_beginning_after_as_of_returns_nothing(): void
    {
        $this->bar($this->index->id, '2026-08-06 09:15:00', 100);

        $this->assertSame([], $this->service->bars(
            $this->index,
            Granularity::M1,
            $this->window('2026-08-07 09:00:00', '2026-08-07 15:00:00'),
            CarbonImmutable::parse('2026-08-06 09:16:00', 'UTC'),
        ));
    }

    /** latestBar is the "price right now" primitive and must respect the same boundary. */
    public function test_latest_bar_is_the_last_one_at_or_before_as_of(): void
    {
        $this->bar($this->index->id, '2026-08-06 09:15:00', 100);
        $this->bar($this->index->id, '2026-08-06 09:20:00', 105);
        $this->bar($this->index->id, '2026-08-06 09:25:00', 110);

        $bar = $this->service->latestBar(
            $this->index, Granularity::M1, CarbonImmutable::parse('2026-08-06 09:21:00', 'UTC'),
        );

        $this->assertSame(105.0, $bar?->close);
    }

    /** A board captured after the instant is not the board that existed at it. */
    public function test_an_option_chain_captured_after_as_of_is_not_used(): void
    {
        $this->capture('2026-08-06 09:15:00', 24000, [['strike' => 24000, 'ce_ltp' => 10.0]]);
        $this->capture('2026-08-06 09:20:00', 24100, [['strike' => 24000, 'ce_ltp' => 99.0]]);

        $chain = $this->service->optionChain('NIFTY', '2026-08-28', CarbonImmutable::parse('2026-08-06 09:17:00', 'UTC'));

        $this->assertSame('2026-08-06 09:15:00', $chain?->ts->format('Y-m-d H:i:s'));
        $this->assertSame(10.0, $chain->strikes[0]->ceLtp, 'the later board must not leak in');
    }

    /** A board far older than the instant is refused, not served as if current. */
    public function test_a_stale_board_is_refused(): void
    {
        $this->capture('2026-08-06 09:15:00', 24000, [['strike' => 24000, 'ce_ltp' => 10.0]]);

        $this->assertNull($this->service->optionChain(
            'NIFTY', '2026-08-28', CarbonImmutable::parse('2026-08-06 14:00:00', 'UTC'), maxAgeMinutes: 15,
        ));
    }

    /** The whole board is returned — no ATM window hiding the wings a condor needs. */
    public function test_the_entire_observed_board_is_returned_with_executable_prices(): void
    {
        $this->capture('2026-08-06 09:15:00', 24000, [
            ['strike' => 23000, 'ce_ltp' => 1000.0, 'ce_bid' => 995.0, 'ce_ask' => 1005.0, 'ce_bid_qty' => 50, 'ce_ask_qty' => 75],
            ['strike' => 24000, 'ce_ltp' => 100.0, 'ce_bid' => 99.0, 'ce_ask' => 101.0, 'ce_bid_qty' => 500, 'ce_ask_qty' => 600],
            ['strike' => 25000, 'ce_ltp' => 2.0],   // far wing, no book reported
        ]);

        $chain = $this->service->optionChain('NIFTY', '2026-08-28', CarbonImmutable::parse('2026-08-06 09:16:00', 'UTC'));

        $this->assertCount(3, $chain->strikes);
        $this->assertSame(99.0, $chain->strikes[1]->ceBid);
        $this->assertSame(600, $chain->strikes[1]->ceAskQty);
        $this->assertSame(100.0, $chain->strikes[1]->mid('CE'));

        $this->assertNull($chain->strikes[2]->ceBid, 'no book reported stays null, never zero');
        $this->assertNull($chain->strikes[2]->mid('CE'), 'and no mid can be computed from it');
    }

    /** Legs carry canonical identity, so a strategy references instrument_id not strings. */
    public function test_strikes_carry_canonical_option_identity(): void
    {
        $ce = $this->option(24000, 'CE');
        $pe = $this->option(24000, 'PE');
        $this->capture('2026-08-06 09:15:00', 24000, [['strike' => 24000, 'ce_ltp' => 100.0]]);

        $chain = $this->service->optionChain('NIFTY', '2026-08-28', CarbonImmutable::parse('2026-08-06 09:16:00', 'UTC'));

        $this->assertSame($ce->id, $chain->strikes[0]->ceInstrumentId);
        $this->assertSame($pe->id, $chain->strikes[0]->peInstrumentId);
    }

    /**
     * The multi-leg primitive: every leg of a structure priced at ONE instant.
     *
     * This is what makes a spread or a condor honest — each leg read from the same board, so no
     * leg can be filled from a moment the others never saw.
     */
    public function test_every_leg_of_a_structure_prices_from_the_same_instant(): void
    {
        $short = $this->option(24000, 'CE');
        $long = $this->option(24200, 'CE');

        $this->capture('2026-08-06 09:15:00', 24000, [
            ['strike' => 24000, 'ce_bid' => 99.0, 'ce_ask' => 101.0],
            ['strike' => 24200, 'ce_bid' => 40.0, 'ce_ask' => 42.0],
        ]);
        // A later board with very different prices, which must not touch this fill.
        $this->capture('2026-08-06 09:30:00', 24500, [
            ['strike' => 24000, 'ce_bid' => 400.0, 'ce_ask' => 402.0],
            ['strike' => 24200, 'ce_bid' => 250.0, 'ce_ask' => 252.0],
        ]);

        $asOf = CarbonImmutable::parse('2026-08-06 09:16:00', 'UTC');

        $shortLeg = $this->service->optionLeg($short->load('underlying'), $asOf);
        $longLeg = $this->service->optionLeg($long->load('underlying'), $asOf);

        $this->assertSame(99.0, $shortLeg?->bid);
        $this->assertSame(42.0, $longLeg?->ask);
        $this->assertTrue($shortLeg->ts->equalTo($longLeg->ts), 'both legs came from one board');

        // Sold at the bid, bought at the ask — the spread a real fill would have paid.
        $this->assertSame(57.0, round($shortLeg->bid - $longLeg->ask, 4));
    }

    /** A contract already expired at the instant is not tradeable at it. */
    public function test_expired_contracts_are_excluded_from_the_tradable_set(): void
    {
        $this->future('2026-08-25');
        $this->future('2026-09-29');

        $tradable = $this->service->tradableContracts(
            'NIFTY', Instrument::KIND_FUTURE, CarbonImmutable::parse('2026-09-01 09:15:00', 'UTC'),
        );

        $this->assertCount(1, $tradable);
        $this->assertSame('2026-09-29', $tradable[0]->expiry_date->toDateString());
    }

    /** A quote older than the staleness bound is not "the current quote". */
    public function test_a_stale_quote_is_not_returned(): void
    {
        DB::table('instrument_quotes')->insert([
            'instrument_id' => $this->index->id, 'ts_utc' => '2026-08-06 09:00:00', 'provider' => 'smartapi',
            'ltp' => 24000, 'bid' => 23999, 'ask' => 24001, 'bid_qty' => 50, 'ask_qty' => 75,
            'open_interest' => 1000, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $fresh = $this->service->quote($this->index, CarbonImmutable::parse('2026-08-06 09:05:00', 'UTC'));
        $this->assertSame(23999.0, $fresh?->bid);
        $this->assertSame(24000.0, $fresh->mid());

        $this->assertNull($this->service->quote($this->index, CarbonImmutable::parse('2026-08-06 12:00:00', 'UTC')));
    }

    /**
     * THE DOCUMENTED EXCEPTION, made executable so nobody discovers it by surprise.
     *
     * PointInTimeMarketData guarantees point-in-time correctness EXCEPT for revisions that
     * overwrite historical values. Only the current revision is stored, so a bar restated after the
     * instant is served at its CORRECTED value — the earlier one was never kept. This test asserts
     * that behaviour deliberately rather than pretending it away, and asserts the count that lets a
     * research run detect it.
     *
     * If revision-perfect reconstruction is ever supported, this test should fail and be rewritten.
     */
    public function test_a_bar_restated_after_the_instant_is_served_corrected_and_counted(): void
    {
        $this->bar($this->index->id, '2026-08-06 09:15:00', 100);

        // The restatement: the bar we would have seen at 09:20 said 100; it now says 250.
        DB::table('instrument_bars')->where('instrument_id', $this->index->id)
            ->update(['close' => 250, 'revision' => 1, 'updated_at' => '2026-08-06 10:00:00']);

        $window = $this->window('2026-08-06 09:00:00', '2026-08-06 09:30:00');
        $asOf = CarbonImmutable::parse('2026-08-06 09:20:00', 'UTC');

        $bars = $this->service->bars($this->index, Granularity::M1, $window, $asOf);

        $this->assertSame(250.0, $bars[0]->close,
            'the corrected value is served — the pre-restatement value was never stored');

        $this->assertSame(1, $this->service->restatementsAfter($this->index, Granularity::M1, $window, $asOf),
            'and the run can detect that its window is affected');

        $this->assertSame(0, $this->service->restatementsAfter(
            $this->index, Granularity::M1, $window, CarbonImmutable::parse('2026-08-06 11:00:00', 'UTC'),
        ), 'a restatement before the instant is simply what we knew by then');
    }

    /** Deterministic: the same question at the same instant gives the same answer. */
    public function test_the_same_question_twice_gives_the_same_answer(): void
    {
        $this->bar($this->index->id, '2026-08-06 09:15:00', 100);
        $this->bar($this->index->id, '2026-08-06 09:16:00', 101);

        $asOf = CarbonImmutable::parse('2026-08-06 09:16:00', 'UTC');
        $window = $this->window('2026-08-06 09:00:00', '2026-08-06 10:00:00');

        $first = $this->service->bars($this->index, Granularity::M1, $window, $asOf);
        $second = $this->service->bars($this->index, Granularity::M1, $window, $asOf);

        $this->assertEquals($first, $second);
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    private function window(string $from, string $to): TimeWindow
    {
        return new TimeWindow(
            CarbonImmutable::parse($from, 'UTC'),
            CarbonImmutable::parse($to, 'UTC'),
            Granularity::M1,
        );
    }

    private function instrument(string $symbol, string $kind, string $key, ?string $expiry = null, ?float $strike = null, ?string $side = null): Instrument
    {
        return Instrument::create([
            'underlying_id' => $this->underlyingId, 'exchange_segment_id' => 1, 'kind' => $kind,
            'symbol' => $symbol, 'canonical_key' => $key, 'expiry_date' => $expiry,
            'strike' => $strike, 'option_type' => $side, 'is_active' => true,
        ]);
    }

    private function option(float $strike, string $side): Instrument
    {
        return $this->instrument(
            "NIFTY{$strike}{$side}", Instrument::KIND_OPTION,
            "NSE:NIFTY:OPT:20260828:{$strike}:{$side}", '2026-08-28', $strike, $side,
        );
    }

    private function future(string $expiry): Instrument
    {
        return $this->instrument('NIFTY'.$expiry.'FUT', Instrument::KIND_FUTURE, 'NSE:NIFTY:FUT:'.$expiry, $expiry);
    }

    private function bar(int $instrumentId, string $ts, float $close): void
    {
        DB::table('instrument_bars')->insert([
            'instrument_id' => $instrumentId, 'granularity' => 'm1', 'ts_utc' => $ts,
            'open' => $close, 'high' => $close, 'low' => $close, 'close' => $close,
            'volume' => 10, 'open_interest' => null, 'provider' => 'smartapi', 'grade' => 0,
            'revision' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param list<array<string, mixed>> $strikes */
    private function capture(string $at, float $atm, array $strikes): void
    {
        $id = DB::table('option_chain_captures')->insertGetId([
            'underlying' => 'NIFTY', 'exchange' => 'nse_fo', 'expiry_date' => '2026-08-28',
            'captured_at' => $at, 'atm_strike' => $atm, 'future_ref' => $atm,
            'leg_count' => count($strikes) * 2, 'status' => 'ok', 'source' => 'kotak',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ($strikes as $row) {
            DB::table('option_chain_strikes')->insert($row + [
                'capture_id' => $id, 'ce_oi' => 0, 'pe_oi' => 0, 'ce_volume' => 0, 'pe_volume' => 0,
            ]);
        }
    }
}
