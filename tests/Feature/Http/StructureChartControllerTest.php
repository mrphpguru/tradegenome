<?php

namespace Tests\Feature\Http;

use App\Http\Controllers\StructureChartController;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

/** The structure validator's candles come from the canonical store: 1-minute bars, resampled to the asked frame. */
class StructureChartControllerTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;

    public function test_a_coarser_frame_is_built_from_the_stored_minutes(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-20 10:00:00', 'UTC'));
        $start = CarbonImmutable::parse('2026-11-20 03:45:00', 'UTC');  // 09:15 IST
        foreach (range(0, 9) as $i) {
            $this->canonicalBar('NIFTY', 'm1', $start->addMinutes($i)->format('Y-m-d H:i:s'), 100 + $i, 101 + $i, 99 + $i, 100.5 + $i);
        }

        $m5 = app()->call([new StructureChartController, '__invoke'], ['symbol' => 'nifty', 'timeframe' => 'm5'])->getData(true);
        $m1 = app()->call([new StructureChartController, '__invoke'], ['symbol' => 'NIFTY', 'timeframe' => 'm1'])->getData(true);

        $this->assertCount(10, $m1['candles']);
        $this->assertCount(2, $m5['candles']);
        $this->assertEquals([100, 105, 99, 104.5], [$m5['candles'][0]['open'], $m5['candles'][0]['high'],
            $m5['candles'][0]['low'], $m5['candles'][0]['close']]);
    }
}
