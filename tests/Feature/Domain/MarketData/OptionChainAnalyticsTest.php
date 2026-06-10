<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Services\OptionChainAnalytics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OptionChainAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private function capture(array $attrs, array $strikes): OptionChainCapture
    {
        $c = OptionChainCapture::create(array_merge([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => now()->addDays(4)->toDateString(),
            'atm_strike' => 100, 'leg_count' => 6, 'status' => 'ok', 'source' => 'kotak',
        ], $attrs));
        $c->strikes()->createMany($strikes);

        return $c;
    }

    public function test_derives_pcr_maxpain_range_delta_and_buildup(): void
    {
        // Day-open: future 100 / OI 1000.
        $this->capture(
            ['captured_at' => now()->subMinutes(45), 'future_ref' => 100, 'future_oi' => 1000],
            [
                ['strike' => 90,  'ce_oi' => 100, 'pe_oi' => 50],
                ['strike' => 100, 'ce_oi' => 200, 'pe_oi' => 200],
                ['strike' => 110, 'ce_oi' => 50,  'pe_oi' => 100],
            ],
        );
        // Latest: future 105 (↑) / OI 1200 (↑) → Long buildup.
        $this->capture(
            ['captured_at' => now(), 'future_ref' => 105, 'future_oi' => 1200],
            [
                ['strike' => 90,  'ce_oi' => 120, 'pe_oi' => 60],
                ['strike' => 100, 'ce_oi' => 210, 'ce_ltp' => 5, 'pe_oi' => 260, 'pe_ltp' => 7],
                ['strike' => 110, 'ce_oi' => 60,  'pe_oi' => 120],
            ],
        );

        $v = (new OptionChainAnalytics)->latestView('TIDX', 5);

        $this->assertNotNull($v);
        $this->assertSame(1.13, $v->pcrFull);     // 440/390
        $this->assertSame(1.24, $v->pcrAtm);      // 260/210 at ATM 100
        $this->assertSame(100.0, $v->maxPain);
        $this->assertSame(93.0, $v->expectedLow);  // 105 − (5+7)
        $this->assertSame(117.0, $v->expectedHigh);

        // ΔOI vs day-open at ATM: CE +10, PE +60.
        $atm = $v->strikes->firstWhere('strike', 100.0);
        $this->assertSame(10, $atm->ceOiChange);
        $this->assertSame(60, $atm->peOiChange);

        $this->assertSame('Long buildup', $v->buildup->label);
        $this->assertSame(200, $v->buildup->oiChange);
    }

    public function test_null_view_when_no_captures(): void
    {
        $this->assertNull((new OptionChainAnalytics)->latestView('NOPE'));
    }
}
