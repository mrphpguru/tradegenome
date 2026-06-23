<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\DTOs\Barrier;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityEvent;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityMap;
use App\Domain\MarketData\Liquidity\DTOs\MarketContext;
use App\Domain\MarketData\Liquidity\Enums\LiquidityEventKind;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use App\Domain\MarketData\Liquidity\Enums\ZoneRole;
use App\Livewire\Market\Support\LiquidityPresenter;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class LiquidityPresenterTest extends TestCase
{
    use LiquidityFixtures;

    private function presenter(): LiquidityPresenter
    {
        return new LiquidityPresenter;
    }

    public function test_barrier_with_a_zone_shows_price_and_why(): void
    {
        $barrier = new Barrier(
            zone: $this->sampleZone(LiquiditySourceType::OiCallWall, price: 25000),
            reason: 'r',
            confidence: 0.9,
            distanceAtr: 2.0,
            whySignificant: ['Call wall', 'Previous day high'],
        );

        $out = $this->presenter()->barrier($barrier);

        $this->assertSame('25,000', $out['price']);
        $this->assertSame(['Call wall', 'Previous day high'], $out['whySignificant']);
    }

    public function test_barrier_none_degrades_to_dash(): void
    {
        $out = $this->presenter()->barrier(Barrier::none());

        $this->assertSame('—', $out['price']);
        $this->assertSame([], $out['whySignificant']);
    }

    public function test_why_significant_is_capped_at_three_bullets(): void
    {
        $barrier = new Barrier(
            zone: $this->sampleZone(LiquiditySourceType::OiCallWall, price: 25000),
            reason: 'r',
            confidence: 0.9,
            distanceAtr: 2.0,
            whySignificant: ['One', 'Two', 'Three', 'Four'],
        );

        $this->assertCount(3, $this->presenter()->barrier($barrier)['whySignificant']);
    }

    public function test_next_event_label_and_fallback(): void
    {
        $event = new LiquidityEvent(LiquidityEventKind::Approaching, 'Price is approaching the previous day high.', null);

        $this->assertSame('Price is approaching the previous day high.', $this->presenter()->nextEvent($event));
        $this->assertSame('No significant liquidity nearby', $this->presenter()->nextEvent(null));
    }

    public function test_market_context_label_and_fallback(): void
    {
        $this->assertSame('Closer to support', $this->presenter()->marketContext(new MarketContext('Closer to support', 0.2)));
        $this->assertSame('In open space', $this->presenter()->marketContext(null));
    }

    public function test_map_rows_expose_only_display_fields_with_a_price_marker(): void
    {
        $map = new LiquidityMap([
            $this->sampleZone(LiquiditySourceType::OiCallWall, price: 25000, strength: 0.8, direction: ZoneDirection::Above, role: ZoneRole::Major),
            $this->sampleZone(LiquiditySourceType::PrevDayLow, price: 24800, strength: 0.5, direction: ZoneDirection::Below, swept: true, role: ZoneRole::Swept),
        ]);

        $rows = $this->presenter()->map($map, 24900.0);

        // Above zone, then the Current Price marker, then the below zone.
        $this->assertSame(['price' => '25,000', 'role' => 'Major', 'width' => 80, 'side' => 'above', 'swept' => false, 'marker' => false], $rows[0]);
        $this->assertSame(['price' => '24,900', 'role' => 'Current Price', 'width' => 0, 'side' => 'at', 'swept' => false, 'marker' => true], $rows[1]);
        $this->assertSame(['price' => '24,800', 'role' => 'Swept', 'width' => 50, 'side' => 'below', 'swept' => true, 'marker' => false], $rows[2]);
    }

    public function test_empty_map_shows_only_the_price_marker(): void
    {
        $rows = $this->presenter()->map(LiquidityMap::empty(), 24900.0);

        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]['marker']);
    }

    public function test_is_deterministic(): void
    {
        $map = new LiquidityMap([$this->sampleZone(LiquiditySourceType::OiCallWall, price: 25000, strength: 0.8, direction: ZoneDirection::Above, role: ZoneRole::Major)]);

        $this->assertSame($this->presenter()->map($map, 24900.0), $this->presenter()->map($map, 24900.0));
    }
}
