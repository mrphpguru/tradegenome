<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\DTOs\DatasetId;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Services\CoverageScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

class CandleCoverageTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;

    private function candle(string $ts, string $granularity): void
    {
        $this->canonicalBarFromLegacyRow([
            'instrument' => 'TIDX', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
            'granularity' => $granularity, 'contract_expiry' => '', 'ts' => $ts,
            'open' => 100, 'high' => 101, 'low' => 99, 'close' => 100, 'volume' => 1, 'oi' => null,
        ]);
    }

    private function id(Granularity $g): DatasetId
    {
        return new DatasetId(DatasetKind::Candle, 'TIDX', DataSource::SmartApiHistorical, $g);
    }

    public function test_daily_candles_give_a_real_bar_count_completeness(): void
    {
        $this->candle('2026-06-10 00:00:00', 'd1');
        $this->candle('2026-06-11 00:00:00', 'd1');
        $this->candle('2026-06-12 00:00:00', 'd1');

        $coverage = app(CoverageScanner::class)->scan($this->id(Granularity::D1));

        $this->assertSame(3, $coverage->actualPoints);
        $this->assertSame(3, $coverage->expectedPoints); // d1 → 1 bar/session × 3 sessions
        $this->assertSame(100.0, $coverage->completeness);
        $this->assertSame([], $coverage->gaps);
    }

    public function test_partial_intraday_session_is_incomplete_with_a_gap(): void
    {
        // 5 five-minute bars on one NSE session (expected 75 = 375 min / 5).
        foreach (range(0, 4) as $i) {
            $this->candle(sprintf('2026-06-12 09:%02d:00', 15 + $i * 5), 'm5');
        }

        $coverage = app(CoverageScanner::class)->scan($this->id(Granularity::M5));

        $this->assertSame(5, $coverage->actualPoints);
        $this->assertSame(75, $coverage->expectedPoints);
        $this->assertEqualsWithDelta(6.66, $coverage->completeness, 0.01); // truncated
        $this->assertCount(1, $coverage->gaps);
    }
}
