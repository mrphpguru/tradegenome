<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Services\PreviousDayOiBaselineService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PreviousDayOiBaselineServiceTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $underlying, string $expiry, string $capturedAt, string $source, array $strikes): OptionChainCapture
    {
        $capture = OptionChainCapture::create([
            'underlying' => $underlying, 'exchange' => 'nse_fo', 'expiry_date' => $expiry,
            'captured_at' => $capturedAt, 'status' => 'ok', 'source' => $source, 'leg_count' => count($strikes) * 2,
        ]);
        $capture->strikes()->createMany($strikes);

        return $capture;
    }

    public function test_prefers_bhavcopy_over_a_same_day_live_capture(): void
    {
        $this->capture('NIFTY', '2026-07-24', '2026-07-23 09:20:00', 'kotak', [
            ['strike' => 23500, 'ce_oi' => 1000, 'ce_ltp' => 1, 'ce_volume' => 1, 'pe_oi' => 900, 'pe_ltp' => 1, 'pe_volume' => 1],
        ]);
        $this->capture('NIFTY', '2026-07-24', '2026-07-23 10:00:00', 'bhavcopy', [
            ['strike' => 23500, 'ce_oi' => 5000, 'ce_ltp' => 1, 'ce_volume' => 1, 'pe_oi' => 4500, 'pe_ltp' => 1, 'pe_volume' => 1],
        ]);

        $baseline = app(PreviousDayOiBaselineService::class)
            ->forExpiry('NIFTY', '2026-07-24', CarbonImmutable::parse('2026-07-24'));

        $this->assertCount(1, $baseline);
        $this->assertSame(5000, $baseline->first()->ceOi);   // bhavcopy wins, not the earlier kotak capture
    }

    public function test_falls_back_to_last_live_capture_when_no_bhavcopy_exists(): void
    {
        // MCX (GOLD/SILVER/CRUDEOIL/NATURALGAS): bhavcopy is bot-blocked (TD-10) — no bhavcopy rows ever.
        $this->capture('GOLD', '2026-08-05', '2026-07-23 15:00:00', 'kotak', [
            ['strike' => 70000, 'ce_oi' => 100, 'ce_ltp' => 1, 'ce_volume' => 1, 'pe_oi' => 90, 'pe_ltp' => 1, 'pe_volume' => 1],
        ]);
        $this->capture('GOLD', '2026-08-05', '2026-07-23 23:29:00', 'kotak', [
            ['strike' => 70000, 'ce_oi' => 300, 'ce_ltp' => 1, 'ce_volume' => 1, 'pe_oi' => 290, 'pe_ltp' => 1, 'pe_volume' => 1],
        ]);

        $baseline = app(PreviousDayOiBaselineService::class)
            ->forExpiry('GOLD', '2026-08-05', CarbonImmutable::parse('2026-07-24'));

        $this->assertSame(300, $baseline->first()->ceOi);   // the LAST capture of the prior day, not the first
    }

    public function test_empty_when_no_prior_capture_exists(): void
    {
        $baseline = app(PreviousDayOiBaselineService::class)
            ->forExpiry('NEWINSTRUMENT', '2026-08-05', CarbonImmutable::parse('2026-07-24'));

        $this->assertTrue($baseline->isEmpty());
    }

    public function test_ignores_a_partial_or_failed_capture(): void
    {
        $capture = $this->capture('NIFTY', '2026-07-24', '2026-07-23 10:00:00', 'kotak', [
            ['strike' => 23500, 'ce_oi' => 999, 'ce_ltp' => 1, 'ce_volume' => 1, 'pe_oi' => 999, 'pe_ltp' => 1, 'pe_volume' => 1],
        ]);
        $capture->update(['status' => 'partial']);

        $baseline = app(PreviousDayOiBaselineService::class)
            ->forExpiry('NIFTY', '2026-07-24', CarbonImmutable::parse('2026-07-24'));

        $this->assertTrue($baseline->isEmpty());
    }

    public function test_ignores_a_different_expiry(): void
    {
        $this->capture('NIFTY', '2026-07-31', '2026-07-23 10:00:00', 'bhavcopy', [
            ['strike' => 23500, 'ce_oi' => 111, 'ce_ltp' => 1, 'ce_volume' => 1, 'pe_oi' => 111, 'pe_ltp' => 1, 'pe_volume' => 1],
        ]);

        $baseline = app(PreviousDayOiBaselineService::class)
            ->forExpiry('NIFTY', '2026-07-24', CarbonImmutable::parse('2026-07-24'));

        $this->assertTrue($baseline->isEmpty());
    }
}
