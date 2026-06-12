<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Readers\FutureReader;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FutureReaderTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $at, ?float $futureRef, ?int $futureOi = null): void
    {
        OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => $at, 'future_ref' => $futureRef, 'future_oi' => $futureOi,
            'atm_strike' => 100, 'leg_count' => 0, 'status' => 'ok', 'source' => 'kotak',
        ]);
    }

    public function test_maps_future_ref_into_snapshot_bars_and_skips_null_refs(): void
    {
        $this->capture('2026-06-11 09:15:00', 18400.5, 1200);
        $this->capture('2026-06-11 09:20:00', null);        // no future_ref → excluded

        $window = new TimeWindow(
            CarbonImmutable::parse('2026-06-11 00:00:00'),
            CarbonImmutable::parse('2026-06-11 23:59:59'),
            Granularity::PerCapture,
        );

        $series = app(FutureReader::class)->read(new DatasetQuery(DatasetKind::Future, 'TIDX', $window));

        $this->assertCount(1, $series->points);
        /** @var Bar $bar */
        $bar = $series->points[0];
        $this->assertInstanceOf(Bar::class, $bar);
        // A price snapshot normalized into a degenerate bar.
        $this->assertSame(18400.5, $bar->open);
        $this->assertSame(18400.5, $bar->high);
        $this->assertSame(18400.5, $bar->low);
        $this->assertSame(18400.5, $bar->close);
        $this->assertSame(1200.0, $bar->oi);
        $this->assertNull($bar->volume);
    }
}
