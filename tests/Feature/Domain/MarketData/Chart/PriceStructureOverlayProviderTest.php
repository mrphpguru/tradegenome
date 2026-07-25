<?php

namespace Tests\Feature\Domain\MarketData\Chart;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Chart\DTOs\ChartWindow;
use App\Domain\MarketData\Chart\Enums\OverlayCadence;
use App\Domain\MarketData\Chart\Overlays\Providers\PriceStructureOverlayProvider;
use App\Domain\MarketData\Context\MarketContext;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Query\PriceStructureReadModel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CHART_VISUALIZATION_SPEC Stage A — the calm default. The Price Structure overlay draws EXACTLY the
 * two bracketing zones (nearest open Demand + Supply) and nothing else — no other zones, no BOS/CHoCH
 * segments — and the pair it draws is the SAME pair the Price Structure card names (§7 parity).
 */
class PriceStructureOverlayProviderTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-07-22 06:00:00');
    }

    private function context(): MarketContext
    {
        return new MarketContext('TSTRUCT', '2026-07-24', '2026-07-22', $this->now, null, null, '15m');
    }

    private function window(Timeframe $tf = Timeframe::M15): ChartWindow
    {
        return new ChartWindow('TSTRUCT', $tf, $this->now->subDays(30), $this->now, 1000);
    }

    private function candle(float $close): void
    {
        MarketCandle::create([
            'instrument' => 'TSTRUCT', 'segment' => 'nse', 'source' => 'test', 'granularity' => 'm15',
            'ts' => $this->now, 'open' => $close, 'high' => $close, 'low' => $close, 'close' => $close, 'volume' => 0,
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

    public function test_draws_only_the_nearest_demand_and_supply_bands(): void
    {
        $this->candle(100.0);
        $this->fact('d-near', 'imbalance.fvg', ['top' => 99.0, 'bottom' => 98.0], 'bullish');            // demand (drawn)
        $this->fact('d-far', 'orderflow.order_block', ['top' => 92.0, 'bottom' => 90.0], 'bullish');     // farther — NOT drawn
        $this->fact('s-near', 'orderflow.order_block', ['top' => 102.0, 'bottom' => 101.0], 'bearish');  // supply (drawn)
        $this->fact('s-far', 'imbalance.fvg', ['top' => 112.0, 'bottom' => 110.0], 'bearish');           // farther — NOT drawn
        // A BOS fact exists but Stage A draws NO segments.
        StructureFact::create([
            'fact_id' => 'bos', 'fact_type' => 'structure.bos', 'symbol' => 'TSTRUCT', 'timeframe' => 'm15',
            'formed_at_index' => 1, 'formed_at_ts' => $this->now->subDays(2), 'confirmed_at_index' => 1,
            'direction' => 'bullish', 'price_ref' => ['shape' => 'level', 'values' => ['price' => 99.5]],
            'attributes' => [], 'layer' => 1, 'detector' => 'test', 'detector_version' => 'v1',
            'params_version' => 'v1', 'schema_version' => 'v1',
        ]);

        $out = app(PriceStructureOverlayProvider::class)->collect($this->context(), $this->window())->toArray();

        $this->assertCount(2, $out['zones']);       // exactly the bracket
        $this->assertCount(0, $out['segments']);    // no structure segments in Stage A

        $zones = collect($out['zones'])->keyBy('id');
        $this->assertSame(99.0, $zones['demand']['priceHigh']);
        $this->assertSame(98.0, $zones['demand']['priceLow']);
        $this->assertNull($zones['demand']['timeFrom']);  // full-width band
        $this->assertNull($zones['demand']['timeTo']);
        $this->assertStringContainsString('34,197,94', $zones['demand']['color']);  // green = demand
        $this->assertSame(102.0, $zones['supply']['priceHigh']);
        $this->assertStringContainsString('239,68,68', $zones['supply']['color']);  // red = supply
    }

    public function test_the_drawn_bands_match_the_card_price_position(): void
    {
        $this->candle(100.0);
        $this->fact('d', 'imbalance.fvg', ['top' => 99.0, 'bottom' => 98.0], 'bullish');
        $this->fact('s', 'orderflow.order_block', ['top' => 102.0, 'bottom' => 101.0], 'bearish');

        $card = app(PriceStructureReadModel::class)->for('TSTRUCT', '15m');
        $zones = collect(app(PriceStructureOverlayProvider::class)->collect($this->context(), $this->window())->toArray()['zones'])->keyBy('id');

        // The chart band IS the card's zone — same numbers, no drift (§7 parity).
        $this->assertSame('98.00 – 99.00', $card->nearestDemand->range);
        $this->assertSame(98.0, $zones['demand']['priceLow']);
        $this->assertSame(99.0, $zones['demand']['priceHigh']);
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

        // 5m maps to no structure-fact timeframe → nothing to draw, honestly.
        $set = app(PriceStructureOverlayProvider::class)->collect($this->context(), $this->window(Timeframe::M5));

        $this->assertTrue($set->isEmpty());
    }

    public function test_empty_when_no_open_zone_exists(): void
    {
        $this->candle(100.0);

        $this->assertTrue(app(PriceStructureOverlayProvider::class)->collect($this->context(), $this->window())->isEmpty());
    }
}
