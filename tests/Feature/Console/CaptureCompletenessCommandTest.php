<?php

namespace Tests\Feature\Console;

use App\Domain\MarketData\Models\CaptureCompletenessDaily;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CaptureCompletenessCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // collection_policies are the sole authority for what is collected (since 5 Aug 2026): seed the option-chain
        // policies from the configured underlyings, every session on, as `market:seed-option-collection-policies` does.
        $sessions = collect(config('marketdata.capture.underlyings', []))->pluck('session')->filter()->unique()->values()->all();
        app(\App\Domain\MarketData\ControlCenter\MarketUniverseService::class)->seedFromCaptureConfig($sessions);
    }

    private function capture(string $underlying, CarbonImmutable $at, string $status = 'ok', int $legCount = 400): void
    {
        OptionChainCapture::create([
            'underlying' => $underlying, 'exchange' => 'nse_fo', 'expiry_date' => $at->addDays(4)->toDateString(),
            'captured_at' => $at, 'future_ref' => 100, 'future_oi' => 0, 'atm_strike' => 100,
            'leg_count' => $legCount, 'status' => $status, 'source' => 'kotak',
        ]);
    }

    public function test_persists_a_rollup_row_per_underlying_and_is_idempotent(): void
    {
        config(['marketdata.capture.cadence_minutes' => 1]); // NSE 375 min → 376 expected slots
        $day = CarbonImmutable::parse('2026-06-12', 'Asia/Kolkata'); // Friday

        $this->capture('NIFTY', $day->setTime(9, 15));
        $this->capture('NIFTY', $day->setTime(9, 20));
        OptionChainDailyBaseline::create([
            'instrument' => 'NIFTY', 'trade_date' => $day->toDateString(),
            'opening_spot' => 100, 'opening_atm' => 100, 'opening_pcr' => 1.0,
            'captured_at' => $day->setTime(9, 15),
        ]);

        $this->artisan('capture:completeness', ['--date' => '2026-06-12'])->assertSuccessful();

        $configured = collect(config('marketdata.capture.underlyings'))->count();
        $this->assertDatabaseCount('capture_completeness_daily', $configured);

        $nifty = CaptureCompletenessDaily::where('underlying', 'NIFTY')->firstOrFail();
        $this->assertSame(2, $nifty->actual_slots);
        $this->assertSame(376, $nifty->expected_slots);
        $this->assertTrue($nifty->baseline_present);
        $this->assertFalse($nifty->healthy);

        // Re-run: upsert, not duplicate.
        $this->artisan('capture:completeness', ['--date' => '2026-06-12'])->assertSuccessful();
        $this->assertDatabaseCount('capture_completeness_daily', $configured);
    }

    public function test_skips_weekends(): void
    {
        // 2026-06-13 is a Saturday.
        $this->artisan('capture:completeness', ['--date' => '2026-06-13'])->assertSuccessful();
        $this->assertDatabaseCount('capture_completeness_daily', 0);
    }
}
