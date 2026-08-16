<?php

namespace Tests\Feature\Domain\MarketData\Chart;

use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Chart\Enums\OverlayCadence;
use App\Domain\MarketData\Chart\Overlays\Providers\PriceStructureOverlayProvider;
use App\Domain\MarketData\Context\InstrumentContext;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Query\PriceStructureReadModel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

/**
 * The chart must tell the SAME story as the Price Structure card — if the card disappeared, the trader
 * could still read the structure from the chart alone. So every field the card names has a drawn
 * equivalent: Price Position → the two bracketing bands; Structure → the latest swing marker + latest
 * BOS / CHoCH break lines. It draws the single latest of each (what the card shows), so it stays calm.
 */
class PriceStructureOverlayProviderTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalInstrument;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-07-22 06:00:00');
    }

    private function context(): InstrumentContext
    {
        return new InstrumentContext('TSTRUCT', '2026-07-24', '2026-07-22', $this->now, null, null, 'm15');
    }

    private function window(Timeframe $tf = Timeframe::M15): ChartWindow
    {
        return new ChartWindow('TSTRUCT', $tf, $this->now->subDays(30), $this->now, 1000);
    }

    private function candle(float $close): void
    {
        $id = $this->seedCanonicalInstrument('TSTRUCT')->id;

        DB::table('instrument_bars')->insert([
            'instrument_id' => $id, 'granularity' => 'm1',
            'ts_utc' => $this->now->format('Y-m-d H:i:s'),
            'open' => $close, 'high' => $close, 'low' => $close, 'close' => $close,
            'volume' => 0, 'provider' => 'test', 'grade' => 0, 'revision' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function fact(string $factId, string $type, array $values, ?string $direction, ?string $lifecycleOf = null): void
    {
        StructureFact::create([
            'fact_id' => $factId, 'fact_type' => $type, 'symbol' => 'TSTRUCT', 'timeframe' => 'm15',
            'formed_at_index' => 1, 'formed_at_ts' => $this->now->subDays(2), 'confirmed_at_index' => 1,
            'direction' => $direction, 'price_ref' => ['shape' => 'zone', 'values' => $values], 'attributes' => [],
            'layer' => 2, 'detector' => 'test', 'detector_version' => 'v1', 'params_version' => 'v1',
            'schema_version' => 'v1', 'lifecycle_of' => $lifecycleOf,
        ]);
    }

    /** A level-shaped fact (swing / BOS / CHoCH) — price_ref carries a single `price`. */
    private function levelFact(string $factId, string $type, float $price, ?string $direction): void
    {
        StructureFact::create([
            'fact_id' => $factId, 'fact_type' => $type, 'symbol' => 'TSTRUCT', 'timeframe' => 'm15',
            'formed_at_index' => 1, 'formed_at_ts' => $this->now->subDays(2), 'confirmed_at_index' => 1,
            'direction' => $direction, 'price_ref' => ['shape' => 'level', 'values' => ['price' => $price]],
            'attributes' => [], 'layer' => 1, 'detector' => 'test', 'detector_version' => 'v1',
            'params_version' => 'v1', 'schema_version' => 'v1',
        ]);
    }

    public function test_draws_the_nearest_demand_and_supply_bands(): void
    {
        $this->candle(100.0);
        $this->fact('d-near', 'imbalance.fvg', ['top' => 99.0, 'bottom' => 98.0], 'bullish');            // demand (drawn)
        $this->fact('d-far', 'orderflow.order_block', ['top' => 92.0, 'bottom' => 90.0], 'bullish');     // farther — NOT drawn
        $this->fact('s-near', 'orderflow.order_block', ['top' => 102.0, 'bottom' => 101.0], 'bearish');  // supply (drawn)
        $this->fact('s-far', 'imbalance.fvg', ['top' => 112.0, 'bottom' => 110.0], 'bearish');           // farther — NOT drawn

        $out = app(PriceStructureOverlayProvider::class)->collect($this->context(), $this->window())->toArray();

        $this->assertCount(2, $out['zones']);       // exactly the bracket
        $zones = collect($out['zones'])->keyBy('id');
        $this->assertSame(99.0, $zones['demand']['priceHigh']);
        $this->assertSame(98.0, $zones['demand']['priceLow']);
        $this->assertNull($zones['demand']['timeFrom']);  // full-width band
        $this->assertNull($zones['demand']['timeTo']);
        $this->assertStringContainsString('34,197,94', $zones['demand']['color']);  // green = demand
        $this->assertSame(102.0, $zones['supply']['priceHigh']);
        $this->assertStringContainsString('239,68,68', $zones['supply']['color']);  // red = supply
    }

    public function test_draws_the_latest_bos_and_choch_break_lines(): void
    {
        $this->candle(100.0);
        $this->levelFact('bos', 'structure.bos', 99.5, 'bullish');
        $this->levelFact('choch', 'structure.choch', 97.25, 'bearish');

        $out = app(PriceStructureOverlayProvider::class)->collect($this->context(), $this->window())->toArray();

        $segments = collect($out['segments'])->keyBy('id');
        $this->assertCount(2, $out['segments']);

        // BOS — a solid, direction-tinted ray at the level that broke, drawn to the right edge.
        $this->assertSame(99.5, $segments['bos']['price1']);
        $this->assertSame(99.5, $segments['bos']['price2']);
        $this->assertSame('BOS', $segments['bos']['label']);
        $this->assertSame('solid', $segments['bos']['style']);
        $this->assertSame($this->now->subDays(2)->getTimestamp(), $segments['bos']['time1']);
        $this->assertSame($this->now->getTimestamp(), $segments['bos']['time2']);   // ray to the window edge

        // CHoCH — dashed, so a change of character reads distinctly from a continuation.
        $this->assertSame(97.25, $segments['choch']['price1']);
        $this->assertSame('CHoCH', $segments['choch']['label']);
        $this->assertSame('dashed', $segments['choch']['style']);
    }

    public function test_draws_the_latest_swing_marker(): void
    {
        $this->candle(100.0);
        $this->levelFact('swing', 'swing.high', 103.0, null);

        $out = app(PriceStructureOverlayProvider::class)->collect($this->context(), $this->window())->toArray();

        $this->assertCount(1, $out['markers']);
        $marker = $out['markers'][0];
        $this->assertSame(103.0, $marker['price']);
        $this->assertSame('aboveBar', $marker['position']);   // a high prints above the bar
        $this->assertSame('arrowDown', $marker['shape']);
        $this->assertSame('Swing High', $marker['text']);
    }

    public function test_the_drawn_bands_match_the_card_price_position(): void
    {
        $this->candle(100.0);
        $this->fact('d', 'imbalance.fvg', ['top' => 99.0, 'bottom' => 98.0], 'bullish');
        $this->fact('s', 'orderflow.order_block', ['top' => 102.0, 'bottom' => 101.0], 'bearish');

        $card = app(PriceStructureReadModel::class)->for('TSTRUCT', 'm15');
        $zones = collect(app(PriceStructureOverlayProvider::class)->collect($this->context(), $this->window())->toArray()['zones'])->keyBy('id');

        // The chart band IS the card's zone — same numbers, no drift.
        $this->assertSame('98.00 – 99.00', $card->nearestDemand->range);
        $this->assertSame(98.0, $zones['demand']['priceLow']);
        $this->assertSame(99.0, $zones['demand']['priceHigh']);
    }

    public function test_the_drawn_structure_matches_the_card(): void
    {
        $this->candle(100.0);
        $this->levelFact('bos', 'structure.bos', 99.5, 'bullish');
        $this->levelFact('swing', 'swing.low', 96.0, null);

        $card = app(PriceStructureReadModel::class)->for('TSTRUCT', 'm15');
        $out = app(PriceStructureOverlayProvider::class)->collect($this->context(), $this->window())->toArray();

        // The card's Structure text and the chart's shapes name the same facts.
        $this->assertSame('Bullish 99.50', $card->bos);
        $this->assertSame(99.5, collect($out['segments'])->firstWhere('id', 'bos')['price1']);
        $this->assertSame('Low 96.00', $card->latestSwing);
        $this->assertSame(96.0, $out['markers'][0]['price']);
        $this->assertSame('belowBar', $out['markers'][0]['position']);   // a low prints below the bar
    }

    public function test_a_mitigated_zone_is_skipped_for_the_next_open_one(): void
    {
        $this->candle(100.0);
        $this->fact('d-closed', 'imbalance.fvg', ['top' => 99.5, 'bottom' => 99.0], 'bullish', null); // nearer...
        $this->fact('d-closed-fill', 'imbalance.fill', ['top' => 0, 'bottom' => 0], 'bullish', 'd-closed'); // ...but filled
        $this->fact('d-open', 'orderflow.order_block', ['top' => 97.0, 'bottom' => 96.0], 'bullish');   // open → drawn

        $zones = collect(app(PriceStructureOverlayProvider::class)->collect($this->context(), $this->window())->toArray()['zones'])->keyBy('id');

        $this->assertSame(97.0, $zones['demand']['priceHigh']);   // walked past the filled one
    }

    public function test_declares_per_bar_cadence(): void
    {
        $this->assertSame(OverlayCadence::PerBar, app(PriceStructureOverlayProvider::class)->cadence());
    }

    public function test_empty_for_a_timeframe_with_no_structure_facts(): void
    {
        $this->candle(100.0);
        $this->fact('d', 'imbalance.fvg', ['top' => 99.0, 'bottom' => 98.0], 'bullish');
        $this->levelFact('bos', 'structure.bos', 99.5, 'bullish');

        // 5m maps to no structure-fact timeframe → nothing to draw, honestly.
        $set = app(PriceStructureOverlayProvider::class)->collect($this->context(), $this->window(Timeframe::M5));

        $this->assertTrue($set->isEmpty());
    }

    public function test_empty_when_no_structure_facts_exist(): void
    {
        $this->candle(100.0);

        $this->assertTrue(app(PriceStructureOverlayProvider::class)->collect($this->context(), $this->window())->isEmpty());
    }
}
