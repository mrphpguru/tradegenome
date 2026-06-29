<?php

namespace Tests\Feature\Domain\MarketData\Acquisition;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;
use App\Domain\MarketData\Acquisition\DTOs\SyncCounts;
use App\Domain\MarketData\Acquisition\Models\DataGap;
use App\Domain\MarketData\Acquisition\Models\SyncCheckpoint;
use App\Domain\MarketData\Acquisition\Models\WatchSetEntry;
use App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry;
use App\Domain\MarketData\Acquisition\Services\DataHealthReport;
use App\Domain\MarketData\Acquisition\Services\GapRepairer;
use App\Domain\MarketData\Acquisition\Services\GapScanner;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Models\TradingCalendarDay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

class DataQualityTest extends TestCase
{
    use RefreshDatabase;
    use SeedsCanonicalInstrument;

    private Instrument $instrument;

    protected function setUp(): void
    {
        parent::setUp();
        $this->instrument = $this->seedCanonicalInstrument('NIFTY');
        // 3 trading days; data will exist for 22 + 24, leaving 23 missing.
        foreach (['2026-06-22', '2026-06-23', '2026-06-24'] as $d) {
            TradingCalendarDay::create([
                'exchange_segment_id' => $this->instrument->exchange_segment_id, 'date' => $d,
                // 1-minute session ⇒ expected = 1 bar, so a single seeded bar is a "complete" session.
                'is_trading_day' => true, 'session_open' => '09:15:00', 'session_close' => '09:16:00',
            ]);
        }
        WatchSetEntry::create([
            'instrument_id' => $this->instrument->id, 'timeframe' => 'm1', 'provider' => 'fake',
            'history_years' => 1, 'overlap_days' => 2, 'priority' => 100, 'is_active' => true,
        ]);
        SyncCheckpoint::create([
            'instrument_id' => $this->instrument->id, 'timeframe' => 'm1', 'provider' => 'fake',
            'backfilled_from' => '2026-06-22 00:00:00', 'last_synced_ts' => '2026-06-24 23:59:00', 'status' => 'ok',
        ]);
    }

    private function bar(string $ts): void
    {
        MarketCandle::create([
            'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
            'granularity' => 'm1', 'contract_expiry' => '', 'ts' => $ts,
            'open' => 100, 'high' => 100, 'low' => 100, 'close' => 100, 'volume' => 1,
        ]);
    }

    public function test_scan_detects_the_missing_session_only(): void
    {
        $this->bar('2026-06-22 09:15:00');
        $this->bar('2026-06-24 09:15:00'); // 23rd missing

        $r = app(GapScanner::class)->scan(WatchSetEntry::first());

        $this->assertSame(3, $r['scanned']);
        $this->assertSame(1, $r['open']);
        $gap = DataGap::first();
        $this->assertSame('2026-06-23', $gap->gap_date->toDateString());
        $this->assertSame(DataGap::STATUS_OPEN, $gap->status);
        $this->assertSame('missing_session', $gap->reason);
        $this->assertSame(1, $gap->expected_bars); // 1-minute session
    }

    public function test_partial_session_is_detected_as_missing_minutes(): void
    {
        // Widen the sessions so each day needs ~8 bars (minutes).
        TradingCalendarDay::where('exchange_segment_id', $this->instrument->exchange_segment_id)
            ->update(['session_close' => '09:23:00']); // 8-minute session → expected 8

        foreach (range(0, 3) as $i) {
            $this->bar(sprintf('2026-06-22 09:%02d:00', 15 + $i)); // 4 bars → partial (< 8)
        }
        foreach (range(0, 7) as $i) {
            $this->bar(sprintf('2026-06-24 09:%02d:00', 15 + $i)); // 8 bars → complete
        }
        // 23rd: 0 bars → missing

        $r = app(GapScanner::class)->scan(WatchSetEntry::first());

        $this->assertSame(2, $r['open']); // partial (22) + missing (23)
        $partial = DataGap::whereDate('gap_date', '2026-06-22')->first();
        $this->assertSame('partial_session', $partial->reason);
        $this->assertSame(8, $partial->expected_bars);
        $this->assertSame(4, $partial->actual_bars);
        $this->assertSame('missing_session', DataGap::whereDate('gap_date', '2026-06-23')->first()->reason);
        $this->assertNull(DataGap::whereDate('gap_date', '2026-06-24')->first()); // complete → no gap
    }

    public function test_rescan_marks_a_gap_filled_when_data_arrives(): void
    {
        $this->bar('2026-06-22 09:15:00');
        $this->bar('2026-06-24 09:15:00');
        app(GapScanner::class)->scan(WatchSetEntry::first());

        $this->bar('2026-06-23 09:15:00'); // data arrives
        $r = app(GapScanner::class)->scan(WatchSetEntry::first());

        $this->assertSame(1, $r['filled']);
        $this->assertSame(DataGap::STATUS_FILLED, DataGap::first()->status);
    }

    public function test_repair_fills_a_gap_when_the_provider_returns_data(): void
    {
        $this->bar('2026-06-22 09:15:00');
        $this->bar('2026-06-24 09:15:00');
        app(GapScanner::class)->scan(WatchSetEntry::first());

        // A provider that successfully fetches the day (writes a bar).
        $registry = new CandleAcquisitionRegistry([$this->fillingProvider()]);
        $result = (new GapRepairer($registry))->repair();

        $this->assertSame(1, $result['filled']);
        $this->assertSame(DataGap::STATUS_FILLED, DataGap::first()->status);
    }

    public function test_repair_marks_unfillable_when_the_source_has_no_data(): void
    {
        $this->bar('2026-06-22 09:15:00');
        $this->bar('2026-06-24 09:15:00');
        app(GapScanner::class)->scan(WatchSetEntry::first());

        // A provider that returns nothing; one attempt → unfillable.
        $registry = new CandleAcquisitionRegistry([$this->emptyProvider()]);
        $result = (new GapRepairer($registry, maxAttempts: 1))->repair();

        $this->assertSame(1, $result['unfillable']);
        $this->assertSame(DataGap::STATUS_UNFILLABLE, DataGap::first()->status);
    }

    public function test_health_report_surfaces_completeness_and_gapped_state(): void
    {
        $this->bar('2026-06-22 09:15:00');
        $this->bar('2026-06-24 09:15:00');
        app(GapScanner::class)->scan(WatchSetEntry::first());

        $rows = app(DataHealthReport::class)->forAll();

        $this->assertCount(1, $rows);
        $this->assertSame('NIFTY', $rows[0]->instrument);
        $this->assertSame(1, $rows[0]->openGaps);
        $this->assertSame('incomplete', $rows[0]->health);
        $this->assertGreaterThan(0, $rows[0]->presentSessions);
    }

    private function fillingProvider(): CandleAcquisition
    {
        return new class implements CandleAcquisition
        {
            public function provider(): string { return 'fake'; }

            public function supports(Instrument $i, Granularity $g): bool { return true; }

            public function acquire(Instrument $i, Granularity $g, TimeWindow $w): SyncCounts
            {
                MarketCandle::create([
                    'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
                    'granularity' => 'm1', 'contract_expiry' => '', 'ts' => $w->from->setTime(9, 15),
                    'open' => 100, 'high' => 100, 'low' => 100, 'close' => 100, 'volume' => 1,
                ]);

                return new SyncCounts(1, 1, 0);
            }
        };
    }

    private function emptyProvider(): CandleAcquisition
    {
        return new class implements CandleAcquisition
        {
            public function provider(): string { return 'fake'; }

            public function supports(Instrument $i, Granularity $g): bool { return true; }

            public function acquire(Instrument $i, Granularity $g, TimeWindow $w): SyncCounts
            {
                return SyncCounts::zero(); // source has nothing
            }
        };
    }
}
