<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use App\Domain\MarketData\Services\CaptureCompletenessScorer;
use App\Domain\MarketData\Services\MarketSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CaptureCompletenessScorerTest extends TestCase
{
    use RefreshDatabase;

    private function scorer(): CaptureCompletenessScorer
    {
        // The fixtures below are spaced at 5-min slots; pin the cadence so these assertions
        // stay cadence-explicit and independent of the production default (now 1 min).
        config([
            'marketdata.capture.cadence_minutes' => 5,
            'marketdata.capture.legacy_config_fallback' => true,
        ]);

        return new CaptureCompletenessScorer(new MarketSession, app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));
    }

    private function capture(string $underlying, CarbonImmutable $at, string $status = 'ok', int $legCount = 400): void
    {
        OptionChainCapture::create([
            'underlying' => $underlying, 'exchange' => 'nse_fo', 'expiry_date' => $at->addDays(4)->toDateString(),
            'captured_at' => $at, 'future_ref' => 100, 'future_oi' => 0, 'atm_strike' => 100,
            'leg_count' => $legCount, 'status' => $status, 'source' => 'kotak',
        ]);
    }

    public function test_scores_actual_vs_expected_slots_with_status_and_baseline(): void
    {
        // 2026-06-12 is a Friday; NSE session 09:15–15:30 → 375 min → 76 expected 5-min slots.
        $day = CarbonImmutable::parse('2026-06-12 00:00:00', 'Asia/Kolkata');

        $this->capture('NIFTY', $day->setTime(9, 15), 'ok');
        $this->capture('NIFTY', $day->setTime(9, 20), 'ok', 350);
        $this->capture('NIFTY', $day->setTime(9, 20, 30), 'partial'); // same 5-min slot → dedup
        $this->capture('NIFTY', $day->setTime(9, 25), 'ok');

        OptionChainDailyBaseline::create([
            'instrument' => 'NIFTY', 'trade_date' => $day->toDateString(),
            'opening_spot' => 100, 'opening_atm' => 100, 'opening_pcr' => 1.0,
            'captured_at' => $day->setTime(9, 15),
        ]);

        $score = $this->scorer()->scoreUnderlying(
            ['name' => 'NIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            $day,
        );

        $this->assertSame(76, $score->expectedSlots);
        $this->assertSame(3, $score->actualSlots);            // four rows, one duplicate slot
        $this->assertSame(['ok' => 3, 'partial' => 1, 'failed' => 0], $score->statusMix);
        $this->assertSame(350, $score->legCountMin);
        $this->assertTrue($score->baselinePresent);
        $this->assertSame(round(3 / 76, 4), $score->score);
        $this->assertFalse($score->healthy);                  // 0.04 ≪ 0.95
    }

    public function test_empty_day_is_zero_and_unhealthy(): void
    {
        $day = CarbonImmutable::parse('2026-06-12 00:00:00', 'Asia/Kolkata');

        $score = $this->scorer()->scoreUnderlying(
            ['name' => 'BANKNIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            $day,
        );

        $this->assertSame(0, $score->actualSlots);
        $this->assertNull($score->legCountMin);
        $this->assertFalse($score->baselinePresent);
        $this->assertSame(0.0, $score->score);
        $this->assertFalse($score->healthy);
    }

    public function test_healthy_when_slots_complete_baseline_present_no_failures(): void
    {
        // MCX session 09:00–23:30 → 870 min → 175 expected slots. Fill them all.
        $day = CarbonImmutable::parse('2026-06-12 00:00:00', 'Asia/Kolkata');
        $open = $day->setTime(9, 0);
        for ($i = 0; $i < 175; $i++) {
            $this->capture('NATURALGAS', $open->addMinutes($i * 5), 'ok', 180);
        }
        OptionChainDailyBaseline::create([
            'instrument' => 'NATURALGAS', 'trade_date' => $day->toDateString(),
            'opening_spot' => 100, 'opening_atm' => 100, 'opening_pcr' => 1.0,
            'captured_at' => $open,
        ]);

        $score = $this->scorer()->scoreUnderlying(
            ['name' => 'NATURALGAS', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
            $day,
        );

        $this->assertSame(175, $score->expectedSlots);
        $this->assertSame(175, $score->actualSlots);
        $this->assertSame(1.0, $score->score);
        $this->assertTrue($score->healthy);
    }

    public function test_expected_slots_follow_configured_cadence(): void
    {
        // Same NSE session (09:15–15:30 → 375 min) at 1-min cadence → 376 expected slots.
        config(['marketdata.capture.cadence_minutes' => 1]);
        $day = CarbonImmutable::parse('2026-06-12 00:00:00', 'Asia/Kolkata');

        $score = (new CaptureCompletenessScorer(new MarketSession, app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class)))->scoreUnderlying(
            ['name' => 'NIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            $day,
        );

        $this->assertSame(376, $score->expectedSlots);
    }

    public function test_score_day_returns_one_per_configured_underlying(): void
    {
        $day = CarbonImmutable::parse('2026-06-12 00:00:00', 'Asia/Kolkata');
        $scores = $this->scorer()->scoreDay($day);

        $configured = collect(config('marketdata.capture.underlyings'))->pluck('name');
        $this->assertCount($configured->count(), $scores);
        $this->assertEqualsCanonicalizing($configured->all(), $scores->pluck('underlying')->all());
    }
}
