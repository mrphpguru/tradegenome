<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Detectors\PrevDayHighDetector;
use App\Domain\MarketData\Liquidity\Detectors\PrevDayLowDetector;
use App\Domain\MarketData\Liquidity\Detectors\RoundNumberDetector;
use App\Domain\MarketData\Liquidity\Detectors\SessionHighDetector;
use App\Domain\MarketData\Liquidity\Detectors\SessionLowDetector;
use App\Domain\MarketData\Liquidity\Detectors\SwingHighDetector;
use App\Domain\MarketData\Liquidity\Detectors\SwingLowDetector;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityInputs;
use App\Domain\MarketData\Liquidity\Enums\LiquidityCategory;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use App\Domain\MarketData\Liquidity\Enums\ZoneRole;
use App\Domain\MarketData\Liquidity\Services\LiquidityInputsBuilder;
use Tests\Support\MarketData\LiquidityFixtures;
use Tests\TestCase;

class PriceLiquidityDetectorTest extends TestCase
{
    use LiquidityFixtures;

    private function inputs(?array $enabledSources = null): LiquidityInputs
    {
        $candles = $this->twoDayCandles();
        $profile = $this->sampleProfile(swingLookback: 2, enabledSources: $enabledSources);

        return (new LiquidityInputsBuilder)->build($candles, null, $profile, $candles[count($candles) - 1]->timestamp);
    }

    public function test_prev_day_high_and_low_detection(): void
    {
        $inputs = $this->inputs();

        $high = (new PrevDayHighDetector)->detect($inputs);
        $this->assertCount(1, $high);
        $this->assertSame(LiquiditySourceType::PrevDayHigh, $high[0]->type);
        $this->assertSame(25010.0, $high[0]->price);
        $this->assertSame(ZoneDirection::Above, $high[0]->direction); // 25010 > 24950
        $this->assertSame(LiquidityCategory::Structural, $high[0]->source);

        $low = (new PrevDayLowDetector)->detect($inputs);
        $this->assertSame(24890.0, $low[0]->price);
        $this->assertSame(ZoneDirection::Below, $low[0]->direction);
    }

    public function test_session_high_and_low_detection(): void
    {
        $inputs = $this->inputs();

        $this->assertSame(25060.0, (new SessionHighDetector)->detect($inputs)[0]->price);
        $this->assertSame(ZoneDirection::Above, (new SessionHighDetector)->detect($inputs)[0]->direction);

        $this->assertSame(24850.0, (new SessionLowDetector)->detect($inputs)[0]->price);
        $this->assertSame(ZoneDirection::Below, (new SessionLowDetector)->detect($inputs)[0]->direction);
    }

    public function test_swing_detection(): void
    {
        $inputs = $this->inputs();

        $highs = array_map(static fn ($z) => $z->price, (new SwingHighDetector)->detect($inputs));
        $lows = array_map(static fn ($z) => $z->price, (new SwingLowDetector)->detect($inputs));

        $this->assertContains(25060.0, $highs);
        $this->assertContains(24850.0, $lows);
    }

    public function test_round_number_detection(): void
    {
        $inputs = $this->inputs();

        $zones = (new RoundNumberDetector)->detect($inputs);
        $prices = array_map(static fn ($z) => $z->price, $zones);

        $this->assertSame([24900.0, 25000.0], $prices);
        $this->assertSame(ZoneDirection::Below, $zones[0]->direction); // 24900 < 24950
        $this->assertSame(ZoneDirection::Above, $zones[1]->direction); // 25000 > 24950
    }

    public function test_disabled_source_yields_no_zones(): void
    {
        // Build inputs with Round Numbers turned off upstream.
        $sources = array_values(array_filter(
            LiquiditySourceType::phase1Defaults(),
            static fn ($s) => $s !== LiquiditySourceType::RoundNumber,
        ));

        $zones = (new RoundNumberDetector)->detect($this->inputs($sources));

        $this->assertSame([], $zones);
    }

    public function test_output_is_deterministic(): void
    {
        $inputs = $this->inputs();

        $a = (new SwingHighDetector)->detect($inputs);
        $b = (new SwingHighDetector)->detect($inputs);

        $key = static fn ($zones) => array_map(static fn ($z) => $z->id.'@'.$z->price.'/'.$z->direction->value, $zones);
        $this->assertSame($key($a), $key($b));
    }

    public function test_zones_are_unscored_candidates_only(): void
    {
        // Step 3 produces detection candidates — no scoring/freshness/confluence/ranking.
        $zone = (new SessionHighDetector)->detect($this->inputs())[0];

        $this->assertSame(0.0, $zone->strength);
        $this->assertSame(0.0, $zone->strengthIntrinsic);
        $this->assertSame(0.0, $zone->confidence);
        $this->assertSame(0.0, $zone->freshnessScore);
        $this->assertFalse($zone->swept);
        $this->assertSame(0, $zone->touches);
        $this->assertSame(ZoneRole::Latent, $zone->role);            // unranked
        $this->assertSame([LiquiditySourceType::SessionHigh], $zone->contributingSources); // no confluence
    }
}
