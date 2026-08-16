<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Enums\BarGrade;
use App\Domain\MarketData\Acquisition\Providers\TwelveDataCandleAcquisition;
use App\Domain\MarketData\Acquisition\Services\BarWriter;
use App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Provider\Health\ProviderHealthRecorder;
use App\Domain\MarketData\Provider\Limits\ProviderLimitRegistry;
use App\Domain\MarketData\Provider\Routing\ProviderRouter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Twelve Data through the SAME canonical path as every other source.
 *
 * The point of these tests is not that a vendor works — it is that a vendor sharing nothing with an
 * Indian broker (symbols not tokens, a separate exchange parameter, US and 24/7 venues, asset
 * classes with no volume) needed no new framework to reach `instrument_bars`.
 */
class TwelveDataCandleAcquisitionTest extends TestCase
{
    use RefreshDatabase;

    private int $forexId;

    private int $equityId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.twelvedata.key' => 'test-key',
            'services.twelvedata.base_url' => 'https://api.twelvedata.com']);

        // The instruments the onboarding migration actually shipped, not test-local doubles — so
        // these tests fail if the real mapping is wrong, which is the only version worth asserting.
        $this->artisan('marketdata:onboard-global-test-universe --live')->assertSuccessful();

        $this->forexId = $this->onboarded('FX:EURUSD:SPOT');
        $this->equityId = $this->onboarded('NASDAQ:AAPL:EQ');
    }

    private function onboarded(string $canonicalKey): int
    {
        $id = DB::table('instruments')->where('canonical_key', $canonicalKey)->value('id');
        $this->assertNotNull($id, "{$canonicalKey} must be onboarded by migration");

        return (int) $id;
    }

    /** The identifier comes from the mapping alone — nothing is constructed from the symbol. */
    public function test_it_resolves_the_identifier_only_through_the_provider_map(): void
    {
        Http::fake();

        $unmapped = $this->instrument('BINANCE:UNMAPPED:SPOT', 'UNMAPPED', null, null);

        $this->assertFalse($this->adapter()->supports(Instrument::find($unmapped), Granularity::M1));
        $this->assertTrue($this->adapter()->supports(Instrument::find($this->forexId), Granularity::M1));

        $this->assertSame([], $this->adapter()->fetch(Instrument::find($unmapped), Granularity::M1, $this->window()));
        Http::assertNothingSent();
    }

    /** Symbol and venue travel as SEPARATE parameters here, and UTC is requested explicitly. */
    public function test_it_sends_the_mapped_symbol_exchange_and_asks_for_utc(): void
    {
        Http::fake(['*' => Http::response(['values' => []])]);

        $this->adapter()->fetch(Instrument::find($this->equityId), Granularity::M15, $this->window());

        Http::assertSent(function ($request) {
            $q = $request->data();

            return $q['symbol'] === 'AAPL'
                && $q['exchange'] === 'NASDAQ'
                && $q['interval'] === '15min'
                && $q['timezone'] === 'UTC'
                && $q['order'] === 'ASC';
        });
    }

    /** Forex has no venue to name, so no exchange is sent rather than an invented one. */
    public function test_it_omits_the_exchange_when_the_mapping_records_none(): void
    {
        Http::fake(['*' => Http::response(['values' => []])]);

        $this->adapter()->fetch(Instrument::find($this->forexId), Granularity::M1, $this->window());

        Http::assertSent(fn ($request) => $request->data()['symbol'] === 'EUR/USD'
            && ! array_key_exists('exchange', $request->data()));
    }

    /** Absent volume is absent, not zero — forex and crypto report none at all. */
    public function test_a_missing_volume_stays_null_rather_than_becoming_zero(): void
    {
        Http::fake(['*' => Http::response(['values' => [
            ['datetime' => '2026-08-06 04:00:00', 'open' => '1.15438', 'high' => '1.15440',
                'low' => '1.15427', 'close' => '1.15438'],
        ]])]);

        $bars = $this->adapter()->fetch(Instrument::find($this->forexId), Granularity::M1, $this->window());

        $this->assertCount(1, $bars);
        $this->assertNull($bars[0]->volume, 'not reported is not the same as nothing traded');
        $this->assertSame(1.15438, $bars[0]->close);
        $this->assertSame('UTC', $bars[0]->ts->timezone->getName());
        $this->assertSame('2026-08-06 04:00:00', $bars[0]->ts->format('Y-m-d H:i:s'));
    }

    /** An equity does report volume, and it survives the same path unchanged. */
    public function test_a_reported_volume_is_carried_through(): void
    {
        Http::fake(['*' => Http::response(['values' => [
            ['datetime' => '2026-08-06 04:01:00', 'open' => '310.93', 'high' => '311.38',
                'low' => '310.89', 'close' => '311.375', 'volume' => '494966'],
        ]])]);

        $bars = $this->adapter()->fetch(Instrument::find($this->equityId), Granularity::M1, $this->window());

        $this->assertSame(494966.0, $bars[0]->volume);
    }

    /** A granularity this source cannot express is refused, not silently substituted. */
    public function test_an_unsupported_granularity_is_refused(): void
    {
        // The vendor publishes no 3-minute interval, so the adapter says so instead of rounding to
        // a neighbouring one and returning bars that are not what was asked for.
        $this->assertFalse($this->adapter()->supports(Instrument::find($this->forexId), Granularity::M3));
        $this->assertFalse($this->adapter()->supports(Instrument::find($this->forexId), Granularity::Tick));
        $this->assertTrue($this->adapter()->supports(Instrument::find($this->forexId), Granularity::D1));
    }

    /** A vendor error yields nothing. Inventing a bar to fill the gap would fabricate market data. */
    public function test_a_vendor_error_returns_no_bars_and_invents_nothing(): void
    {
        Http::fake(['*' => Http::response(['status' => 'error', 'code' => 429,
            'message' => 'You have run out of API credits'])]);

        $this->assertSame([], $this->adapter()->fetch(Instrument::find($this->forexId), Granularity::M1, $this->window()));
    }

    /** Bars outside the requested window are dropped, so a generous response cannot widen it. */
    public function test_bars_outside_the_requested_window_are_discarded(): void
    {
        Http::fake(['*' => Http::response(['values' => [
            ['datetime' => '2026-08-06 03:00:00', 'open' => '1', 'high' => '1', 'low' => '1', 'close' => '1'],
            ['datetime' => '2026-08-06 04:30:00', 'open' => '2', 'high' => '2', 'low' => '2', 'close' => '2'],
        ]])]);

        $bars = $this->adapter()->fetch(Instrument::find($this->forexId), Granularity::M1, $this->window());

        $this->assertCount(1, $bars);
        $this->assertSame('04:30:00', $bars[0]->ts->format('H:i:s'));
    }

    /**
     * The whole point: policy precedence → router → this adapter → BarWriter → instrument_bars,
     * with no Twelve-Data-specific step anywhere in it.
     */
    public function test_it_routes_and_writes_through_the_canonical_path(): void
    {
        Http::fake(['*' => Http::response(['values' => [
            ['datetime' => '2026-08-06 04:10:00', 'open' => '1.1543', 'high' => '1.1545',
                'low' => '1.1542', 'close' => '1.1544'],
        ]])]);

        $instrument = Instrument::find($this->forexId);

        $router = new ProviderRouter(
            new CandleAcquisitionRegistry([$this->adapter()]),
            new ProviderLimitRegistry((array) config('provider_limits.providers')),
            new ProviderHealthRecorder(),
        );

        $result = $router->fetchCandles($instrument, Granularity::M1, $this->window(), ['twelvedata']);

        $this->assertSame('twelvedata', $result->usedProvider);
        $this->assertCount(1, $result->bars);

        app(BarWriter::class)->write($instrument, Granularity::M1, 'twelvedata', BarGrade::ObservedPrimary, $result->bars);

        $row = DB::table('instrument_bars')->where('instrument_id', $this->forexId)->first();

        $this->assertNotNull($row, 'a global vendor must land in the same canonical store');
        $this->assertSame('m1', $row->granularity);
        $this->assertSame('twelvedata', $row->provider);
        $this->assertSame('2026-08-06 04:10:00', (string) $row->ts_utc);
        $this->assertNull($row->volume);
    }

    /** A venue this vendor's coverage is unestablished for must not become a silent fallback. */
    public function test_indian_venues_are_declared_unsupported_so_it_cannot_serve_them(): void
    {
        // No fixture: the shipped declaration itself must do the blocking.
        $this->assertTrue(DB::table('provider_capabilities')
            ->where(['provider' => 'twelvedata', 'venue_code' => 'NSE', 'fact_type' => 'bars', 'is_supported' => false])
            ->exists());

        $nseId = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'exchange_segment_id' => 1, 'kind' => 'future',
            'symbol' => 'N26AUGFUT', 'canonical_key' => 'NSE:N:FUT:20260825',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $router = new ProviderRouter(
            new CandleAcquisitionRegistry([$this->adapter()]),
            new ProviderLimitRegistry((array) config('provider_limits.providers')),
            new ProviderHealthRecorder(),
        );

        Http::fake();
        $result = $router->fetchCandles(Instrument::find($nseId), Granularity::M1, $this->window(), ['twelvedata']);

        $this->assertFalse($result->succeeded());
        Http::assertNothingSent();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    private function adapter(): TwelveDataCandleAcquisition
    {
        return new TwelveDataCandleAcquisition(
            new ProviderLimitRegistry((array) config('provider_limits.providers')),
        );
    }

    private function window(): TimeWindow
    {
        return new TimeWindow(
            CarbonImmutable::parse('2026-08-06 04:00:00', 'UTC'),
            CarbonImmutable::parse('2026-08-06 05:00:00', 'UTC'),
            Granularity::M1,
        );
    }

    private function instrument(string $key, string $symbol, ?string $providerSymbol, ?string $segment): int
    {
        $id = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'exchange_segment_id' => 1, 'kind' => 'spot',
            'symbol' => $symbol, 'canonical_key' => $key,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        if ($providerSymbol !== null) {
            DB::table('provider_instrument_map')->insert([
                'instrument_id' => $id, 'provider' => 'twelvedata', 'provider_token' => null,
                'provider_symbol' => $providerSymbol, 'provider_segment' => $segment,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }
}
