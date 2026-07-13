<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Services\CandleHealth;
use App\Domain\MarketData\Services\MarketSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CandleHealthTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Seed m1 bars for one instrument, one per minute from 09:15 IST up to $lastHm. */
    private function seedNifty(string $day, string $lastHm): int
    {
        $t = CarbonImmutable::parse("$day 09:15", 'Asia/Kolkata');
        $end = CarbonImmutable::parse("$day $lastHm", 'Asia/Kolkata');
        $n = 0;
        while ($t->lte($end)) {
            MarketCandle::create([
                'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
                'granularity' => 'm1', 'contract_expiry' => '', 'ts' => $t,
                'open' => '100', 'high' => '101', 'low' => '99', 'close' => '100', 'volume' => 0,
            ]);
            $t = $t->addMinute();
            $n++;
        }

        return $n;
    }

    public function test_full_coverage_during_open_session_reads_live_and_healthy(): void
    {
        // Monday 12:00 IST — NSE open (09:15–15:30).
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13 12:00', 'Asia/Kolkata'));
        $seeded = $this->seedNifty('2026-07-13', '11:59'); // fresh (1 min old), full coverage so far

        $snap = app(CandleHealth::class)->snapshot();
        $nifty = collect($snap['rows'])->firstWhere('name', 'NIFTY');

        $this->assertTrue($nifty['open']);
        $this->assertSame('live', $nifty['status']);
        $this->assertFalse($nifty['stale']);
        $this->assertFalse($nifty['gappy']);
        $this->assertSame($seeded, $nifty['todayBars']);
        $this->assertSame(1.0, $nifty['coverage']);
    }

    public function test_no_recent_bar_while_open_reads_stale(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13 12:00', 'Asia/Kolkata'));
        // Last bar at 11:00 — 60 min old, well past the stale threshold, while market is open.
        $this->seedNifty('2026-07-13', '11:00');

        $snap = app(CandleHealth::class)->snapshot();
        $nifty = collect($snap['rows'])->firstWhere('name', 'NIFTY');

        $this->assertTrue($nifty['stale']);
        $this->assertSame('stale', $nifty['status']);
        $this->assertFalse($snap['healthy']);
    }

    public function test_missing_bars_beyond_tolerance_reads_gap(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-13 12:00', 'Asia/Kolkata'));
        // Fresh last bar (11:59) but a big hole earlier: only seed the last 5 minutes.
        $t = CarbonImmutable::parse('2026-07-13 11:55', 'Asia/Kolkata');
        for ($i = 0; $i < 5; $i++) {
            MarketCandle::create([
                'instrument' => 'NIFTY', 'segment' => 'nse_idx', 'source' => 'smartapi_historical',
                'granularity' => 'm1', 'contract_expiry' => '', 'ts' => $t->addMinutes($i),
                'open' => '100', 'high' => '101', 'low' => '99', 'close' => '100', 'volume' => 0,
            ]);
        }

        $snap = app(CandleHealth::class)->snapshot();
        $nifty = collect($snap['rows'])->firstWhere('name', 'NIFTY');

        $this->assertFalse($nifty['stale']);
        $this->assertTrue($nifty['gappy']);
        $this->assertSame('gap', $nifty['status']);
    }

    public function test_expected_elapsed_minutes_is_null_on_weekend(): void
    {
        // 2026-07-11 is a Saturday.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-07-11 12:00', 'Asia/Kolkata'));
        $this->assertNull(app(MarketSession::class)->expectedElapsedMinutes('nse'));

        $snap = app(CandleHealth::class)->snapshot();
        $nifty = collect($snap['rows'])->firstWhere('name', 'NIFTY');
        $this->assertNull($nifty['expected']);
        $this->assertNull($nifty['coverage']);
        $this->assertFalse($nifty['stale']); // market closed → never stale
    }
}
