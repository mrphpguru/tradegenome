<?php

namespace Tests\Unit\Domain\MarketData;

use App\Domain\MarketData\Support\Black76;
use PHPUnit\Framework\TestCase;

class Black76Test extends TestCase
{
    public function test_norm_cdf_anchors(): void
    {
        $this->assertEqualsWithDelta(0.5, Black76::normCdf(0.0), 1e-6);
        $this->assertEqualsWithDelta(0.8413447, Black76::normCdf(1.0), 1e-5);
        $this->assertEqualsWithDelta(0.1586553, Black76::normCdf(-1.0), 1e-5);
    }

    public function test_implied_vol_round_trips_the_price(): void
    {
        $f = 24000.0;
        $k = 24000.0;
        $t = 5.0 / 365.0;
        $vol = 0.18;

        $price = Black76::price($f, $k, $t, $vol, true);
        $iv = Black76::impliedVol($price, $f, $k, $t, true);

        $this->assertNotNull($iv);
        $this->assertEqualsWithDelta($vol, $iv, 1e-3);
    }

    public function test_atm_delta_is_about_half_and_obeys_put_call_parity(): void
    {
        $f = 24000.0;
        $k = 24000.0;
        $t = 5.0 / 365.0;
        $vol = 0.18;

        $ce = Black76::delta($f, $k, $t, $vol, true);
        $pe = Black76::delta($f, $k, $t, $vol, false);

        $this->assertNotNull($ce);
        $this->assertNotNull($pe);
        $this->assertEqualsWithDelta(0.5, $ce, 0.02);
        // Forward-delta parity: call - put = 1.
        $this->assertEqualsWithDelta(1.0, $ce - $pe, 1e-6);
    }

    public function test_iv_is_null_when_price_is_at_or_below_intrinsic(): void
    {
        // Deep ITM call quoted at exactly intrinsic — no time value, IV undefined.
        $iv = Black76::impliedVol(1000.0, 25000.0, 24000.0, 3.0 / 365.0, true);
        $this->assertNull($iv);
    }

    public function test_expired_option_delta_falls_back_to_intrinsic_sign(): void
    {
        // t = 0: ITM call → 1, OTM call → 0.
        $this->assertSame(1.0, Black76::delta(24100.0, 24000.0, 0.0, null, true));
        $this->assertSame(0.0, Black76::delta(23900.0, 24000.0, 0.0, null, true));
        $this->assertSame(-1.0, Black76::delta(23900.0, 24000.0, 0.0, null, false));
    }
}
