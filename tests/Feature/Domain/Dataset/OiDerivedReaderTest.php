<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\OiFrame;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Readers\OiDerivedReader;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OiDerivedReaderTest extends TestCase
{
    use RefreshDatabase;

    private function baseline(string $date, string $at, float $pcr): void
    {
        $capture = OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => $at, 'future_ref' => 100, 'atm_strike' => 100,
            'leg_count' => 0, 'status' => 'ok', 'source' => 'kotak',
        ]);

        OptionChainDailyBaseline::create([
            'instrument' => 'TIDX', 'trade_date' => $date, 'capture_id' => $capture->id,
            'opening_spot' => 100, 'opening_atm' => 100, 'opening_pcr' => $pcr, 'captured_at' => $at,
        ]);
    }

    public function test_maps_persisted_opening_pcr_into_oi_frames_and_leaves_computed_fields_null(): void
    {
        $this->baseline('2026-06-10', '2026-06-10 09:15:00', 0.92);
        $this->baseline('2026-06-11', '2026-06-11 09:15:00', 1.18);

        $window = new TimeWindow(
            CarbonImmutable::parse('2026-06-11 00:00:00'),
            CarbonImmutable::parse('2026-06-11 23:59:59'),
            Granularity::PerCapture,
        );

        $series = app(OiDerivedReader::class)->read(new DatasetQuery(DatasetKind::OiDerived, 'TIDX', $window));

        $this->assertCount(1, $series->points); // window-filtered to the 06-11 baseline
        /** @var OiFrame $frame */
        $frame = $series->points[0];
        $this->assertInstanceOf(OiFrame::class, $frame);
        $this->assertSame(1.18, $frame->pcr);
        // Analytics that are not persisted stay null — the reader does not compute them.
        $this->assertNull($frame->maxPain);
        $this->assertNull($frame->classification);
        $this->assertNull($frame->callWall);
    }
}
