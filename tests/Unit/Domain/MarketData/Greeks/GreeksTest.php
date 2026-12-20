<?php

namespace Tests\Unit\Domain\MarketData\Greeks;

use App\Domain\MarketData\Greeks\Black76;
use App\Domain\MarketData\Greeks\OptionGreeksCalculator;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class GreeksTest extends TestCase
{
    public function test_normal_cdf_anchor_points(): void
    {
        $this->assertEqualsWithDelta(0.5, Black76::cdf(0.0), 1e-9);
        $this->assertEqualsWithDelta(0.8413447, Black76::cdf(1.0), 1e-6);
        $this->assertEqualsWithDelta(0.1586553, Black76::cdf(-1.0), 1e-6);
    }

    public function test_atm_call_and_put_match_closed_form_with_zero_rate(): void
    {
        // F=K=100, T=1, r=0, sigma=0.2 → price = F(2N(0.1)-1) ≈ 7.9656; call == put by symmetry.
        $call = Black76::metrics('CE', 100, 100, 1.0, 0.0, 0.2);
        $put = Black76::metrics('PE', 100, 100, 1.0, 0.0, 0.2);

        $this->assertEqualsWithDelta(7.9656, $call['price'], 1e-3);
        $this->assertEqualsWithDelta(7.9656, $put['price'], 1e-3);
    }

    public function test_put_call_parity_holds(): void
    {
        $f = 110.0;
        $k = 100.0;
        $t = 0.5;
        $r = 0.065;
        $call = Black76::metrics('CE', $f, $k, $t, $r, 0.3)['price'];
        $put = Black76::metrics('PE', $f, $k, $t, $r, 0.3)['price'];

        // Black-76 parity: C − P = e^{−rT}(F − K).
        $this->assertEqualsWithDelta(exp(-$r * $t) * ($f - $k), $call - $put, 1e-6);
    }

    public function test_delta_signs_and_bounds(): void
    {
        $call = Black76::metrics('CE', 100, 100, 1.0, 0.0, 0.2);
        $put = Black76::metrics('PE', 100, 100, 1.0, 0.0, 0.2);

        $this->assertGreaterThan(0.0, $call['delta']);
        $this->assertLessThan(1.0, $call['delta']);
        $this->assertLessThan(0.0, $put['delta']);
        $this->assertGreaterThan(-1.0, $put['delta']);
    }

    public function test_implied_vol_round_trips(): void
    {
        $price = Black76::metrics('CE', 105, 100, 0.25, 0.065, 0.27)['price'];

        $iv = Black76::impliedVol($price, 105, 100, 0.25, true, 0.065);

        $this->assertNotNull($iv);
        $this->assertEqualsWithDelta(0.27, $iv, 1e-3);
    }

    public function test_unsolvable_price_returns_null(): void
    {
        // Price above the no-arb ceiling (exceeds discounted future) → no real IV.
        $this->assertNull(Black76::impliedVol(999.0, 100, 100, 0.25, true, 0.065));
        $this->assertNull(Black76::impliedVol(0.0, 100, 100, 0.25, true, 0.065));
        // Deep ITM call at or below its discounted intrinsic value: no time value, no IV.
        $this->assertNull(Black76::impliedVol(999.0, 25000.0, 24000.0, 3.0 / 365.0, true));
    }

    public function test_calculator_for_leg_produces_display_units(): void
    {
        $calc = new OptionGreeksCalculator;

        $capturedAt = CarbonImmutable::parse('2026-06-12 11:00', 'Asia/Kolkata');
        $expiry = CarbonImmutable::parse('2026-06-26 15:30', 'Asia/Kolkata');
        $price = Black76::metrics('CE', 23500, 23500, 0.04, 0.065, 0.15)['price'];

        $g = $calc->forLeg('CE', $price, 23500, 23500, $capturedAt, $expiry);

        $this->assertNotNull($g);
        $this->assertGreaterThan(0.0, $g->iv);
        $this->assertGreaterThan(0.0, $g->delta);
        // Theta is per-day decay (negative for a long option).
        $this->assertLessThan(0.0, $g->theta);
    }

    public function test_calculator_returns_null_for_non_positive_price(): void
    {
        $calc = new OptionGreeksCalculator;
        $capturedAt = CarbonImmutable::parse('2026-06-12 11:00', 'Asia/Kolkata');
        $expiry = CarbonImmutable::parse('2026-06-26 15:30', 'Asia/Kolkata');

        $this->assertNull($calc->forLeg('CE', 0.0, 23500, 23500, $capturedAt, $expiry));
    }

    public function test_the_chain_page_and_the_engines_use_the_one_library_rate_and_units(): void
    {
        $this->assertSame(0.065, Black76::rate());
        $f = 24000.0;
        $t = 5.0 / 365.0;
        $price = Black76::price($f, $f, $t, 0.18, true);
        $this->assertEqualsWithDelta(0.18, Black76::impliedVol($price, $f, $f, $t, true), 1e-9);
        $ce = Black76::delta($f, $f, $t, 0.18, true);
        $pe = Black76::delta($f, $f, $t, 0.18, false);
        $this->assertEqualsWithDelta(exp(-0.065 * $t), $ce - $pe, 1e-12);  // discounted delta parity
        $this->assertSame(1.0, Black76::delta(24100.0, 24000.0, 0.0, null, true));
        $this->assertSame(-1.0, Black76::delta(23900.0, 24000.0, 0.0, null, false));
        $g = Black76::greeks($f, $f, $t, 0.18, true);
        $m = Black76::metrics('CE', $f, $f, $t, 0.065, 0.18);
        $this->assertEqualsWithDelta($m['theta'] / 365, $g['theta'], 1e-12);
        $this->assertEqualsWithDelta($m['vega'] / 100, $g['vega'], 1e-12);
    }
}
