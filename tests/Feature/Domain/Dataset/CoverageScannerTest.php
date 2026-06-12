<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Services\CoverageScanner;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CoverageScannerTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $instrument, string $exchange, string $source, string $at, float $px = 100.0): void
    {
        OptionChainCapture::create([
            'underlying' => $instrument, 'exchange' => $exchange, 'expiry_date' => '2026-06-25',
            'captured_at' => $at, 'future_ref' => $px, 'atm_strike' => $px,
            'leg_count' => 0, 'status' => 'ok', 'source' => $source,
        ]);
    }

    private function id(DataSource $source, string $instrument = 'TIDX', DatasetKind $kind = DatasetKind::OptionChain): DatasetId
    {
        return new DatasetId($kind, $instrument, $source, Granularity::PerCapture);
    }

    public function test_eod_bhavcopy_is_complete_at_one_point_per_session(): void
    {
        $this->capture('TIDX', 'nse_fo', 'bhavcopy', '2026-06-10 15:30:00');
        $this->capture('TIDX', 'nse_fo', 'bhavcopy', '2026-06-11 15:30:00');
        $this->capture('TIDX', 'nse_fo', 'bhavcopy', '2026-06-12 15:30:00');

        $coverage = app(CoverageScanner::class)->scan($this->id(DataSource::Bhavcopy));

        $this->assertSame(3, $coverage->actualPoints);
        $this->assertSame(3, $coverage->expectedPoints);      // 3 sessions × 1/session
        $this->assertSame(100.0, $coverage->completeness);
        $this->assertSame([], $coverage->gaps);               // EOD: one/day is complete
    }

    public function test_partial_live_session_is_incomplete_and_flags_a_gap_and_regime(): void
    {
        // 5 kotak captures on one NSE session, price falling 100 → 98 (Trending Down).
        foreach (range(0, 4) as $i) {
            $this->capture('TIDX', 'nse_fo', 'kotak', sprintf('2026-06-12 09:%02d:00', 15 + $i), 100 - $i * 0.5);
        }

        $coverage = app(CoverageScanner::class)->scan($this->id(DataSource::KotakLive));

        $this->assertSame(5, $coverage->actualPoints);
        $this->assertSame(75, $coverage->expectedPoints);     // NSE 375 min / 5 min
        $this->assertEqualsWithDelta(6.66, $coverage->completeness, 0.01); // truncated, not rounded
        $this->assertCount(1, $coverage->gaps);               // the one incomplete day
        $this->assertSame(['Trending Down' => 1], $coverage->regimeSessions);
    }

    public function test_unknown_dataset_is_empty(): void
    {
        $coverage = app(CoverageScanner::class)->scan($this->id(DataSource::KotakLive, 'NOPE'));

        $this->assertSame(0, $coverage->actualPoints);
        $this->assertSame(0.0, $coverage->completeness);
        $this->assertNull($coverage->start);
        $this->assertTrue($coverage->isEmpty());
    }

    public function test_window_filters_to_the_requested_range(): void
    {
        $this->capture('TIDX', 'nse_fo', 'bhavcopy', '2026-06-10 15:30:00');
        $this->capture('TIDX', 'nse_fo', 'bhavcopy', '2026-06-11 15:30:00');
        $this->capture('TIDX', 'nse_fo', 'bhavcopy', '2026-06-12 15:30:00');

        $window = new TimeWindow(
            CarbonImmutable::parse('2026-06-11 00:00:00'),
            CarbonImmutable::parse('2026-06-11 23:59:59'),
            Granularity::PerCapture,
        );

        $coverage = app(CoverageScanner::class)->scan($this->id(DataSource::Bhavcopy), $window);

        $this->assertSame(1, $coverage->actualPoints);
    }
}
