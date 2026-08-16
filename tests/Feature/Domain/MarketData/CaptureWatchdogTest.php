<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Services\CaptureWatchdog;
use App\Domain\MarketData\Services\MarketSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CaptureWatchdogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['marketdata.capture.legacy_config_fallback' => true]);
        config(['marketdata.capture.underlyings' => [
            ['name' => 'NIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
            ['name' => 'NATURALGAS', 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
        ]]);
        config(['marketdata.capture.watchdog' => [
            'enabled' => true,
            'stale_after_minutes' => 3,
            'critical_stale_after_minutes' => 2,
            'critical_segments' => ['mcx_fo'],
            'webhook_url' => '',
        ]]);
    }

    private function watchdog(): CaptureWatchdog
    {
        return new CaptureWatchdog(new MarketSession, app(\App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog::class), app(\App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar::class));
    }

    private function capture(string $underlying, string $segment, CarbonImmutable $at, string $status = 'ok', string $source = 'kotak'): void
    {
        OptionChainCapture::create([
            'underlying' => $underlying, 'exchange' => $segment, 'expiry_date' => $at->addDays(4)->toDateString(),
            // Store the instant in app tz (as live capture + bhavcopy do) so the Eloquent
            // datetime round-trip preserves it rather than reinterpreting IST wall-time as UTC.
            'captured_at' => $at->setTimezone(config('app.timezone', 'UTC')),
            'future_ref' => 100, 'future_oi' => 0, 'atm_strike' => 100,
            'leg_count' => 10, 'status' => $status, 'source' => $source,
        ]);
    }

    public function test_fresh_boards_raise_no_alerts(): void
    {
        $now = CarbonImmutable::parse('2026-06-12 11:00', 'Asia/Kolkata'); // Friday, both markets open
        $this->capture('NIFTY', 'nse_fo', $now->subMinute());
        $this->capture('NATURALGAS', 'mcx_fo', $now->subMinute());

        $this->assertSame([], $this->watchdog()->check($now));
    }

    public function test_stale_nse_board_is_a_warning(): void
    {
        $now = CarbonImmutable::parse('2026-06-12 11:00', 'Asia/Kolkata');
        $this->capture('NIFTY', 'nse_fo', $now->subMinutes(10)); // > 3 min → stale
        $this->capture('NATURALGAS', 'mcx_fo', $now->subMinute());

        $alerts = $this->watchdog()->check($now);

        $this->assertCount(1, $alerts);
        $this->assertSame('NIFTY', $alerts[0]->underlying);
        $this->assertSame('warning', $alerts[0]->severity);
        $this->assertSame('stale', $alerts[0]->reason);
    }

    public function test_stale_mcx_board_is_critical_on_a_tighter_threshold(): void
    {
        $now = CarbonImmutable::parse('2026-06-12 11:00', 'Asia/Kolkata');
        $this->capture('NIFTY', 'nse_fo', $now->subMinute());
        $this->capture('NATURALGAS', 'mcx_fo', $now->subMinutes(4)); // > 2 min critical threshold

        $alerts = $this->watchdog()->check($now);

        $this->assertCount(1, $alerts);
        $this->assertSame('NATURALGAS', $alerts[0]->underlying);
        $this->assertTrue($alerts[0]->isCritical());
        $this->assertSame('stale', $alerts[0]->reason);
    }

    public function test_smartapi_source_counts_as_a_live_board(): void
    {
        $now = CarbonImmutable::parse('2026-06-12 11:00', 'Asia/Kolkata');
        // Failover filled NIFTY via SmartAPI — must count, not be ignored as non-kotak.
        $this->capture('NIFTY', 'nse_fo', $now->subMinute(), 'ok', 'smartapi');
        $this->capture('NATURALGAS', 'mcx_fo', $now->subMinute());

        $this->assertSame([], $this->watchdog()->check($now));
    }

    public function test_bhavcopy_does_not_count_as_a_live_board(): void
    {
        $now = CarbonImmutable::parse('2026-06-12 11:00', 'Asia/Kolkata');
        // Only an EOD bhavcopy row exists — that is not live continuity.
        $this->capture('NIFTY', 'nse_fo', $now->subMinute(), 'ok', 'bhavcopy');
        $this->capture('NATURALGAS', 'mcx_fo', $now->subMinute());

        $alerts = $this->watchdog()->check($now);

        $this->assertCount(1, $alerts);
        $this->assertSame('NIFTY', $alerts[0]->underlying);
    }

    public function test_closed_market_is_never_flagged(): void
    {
        $now = CarbonImmutable::parse('2026-06-13 11:00', 'Asia/Kolkata'); // Saturday

        $this->assertSame([], $this->watchdog()->check($now));
    }

    public function test_no_false_alarm_in_the_first_minutes_after_open(): void
    {
        config(['marketdata.capture.underlyings' => [
            ['name' => 'NIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse'],
        ]]);
        // 09:16 IST — one minute into the NSE session, below the 3-min threshold, no board yet.
        $now = CarbonImmutable::parse('2026-06-12 09:16', 'Asia/Kolkata');

        $this->assertSame([], $this->watchdog()->check($now));
    }

    public function test_failed_status_is_flagged_even_when_recent(): void
    {
        $now = CarbonImmutable::parse('2026-06-12 11:00', 'Asia/Kolkata');
        $this->capture('NIFTY', 'nse_fo', $now->subMinute(), 'failed');
        $this->capture('NATURALGAS', 'mcx_fo', $now->subMinute());

        $alerts = $this->watchdog()->check($now);

        $this->assertCount(1, $alerts);
        $this->assertSame('NIFTY', $alerts[0]->underlying);
        $this->assertSame('failed', $alerts[0]->reason);
    }
}
