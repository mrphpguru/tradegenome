<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use App\Domain\MarketData\Services\DailyBaselineRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailyBaselineRecorderTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $time, float $atm, float $spot, array $strikes, string $status = 'ok'): OptionChainCapture
    {
        $c = OptionChainCapture::create([
            'underlying' => 'NIFTY', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => CarbonImmutable::parse("2026-06-11 {$time}", 'Asia/Kolkata')->setTimezone('UTC'),
            'future_ref' => $spot, 'atm_strike' => $atm, 'leg_count' => count($strikes) * 2,
            'status' => $status, 'source' => 'kotak',
        ]);
        $c->strikes()->createMany($strikes);

        return $c->load('strikes');
    }

    public function test_records_baseline_from_first_ok_capture_and_is_immutable(): void
    {
        $recorder = new DailyBaselineRecorder;

        $open = $this->capture('09:15', 23000, 23010, [
            ['strike' => 23000, 'ce_oi' => 100, 'pe_oi' => 150],
        ]);
        $recorder->ensure($open);

        // A later capture the same day must NOT change the frozen baseline.
        $later = $this->capture('10:00', 23100, 23110, [
            ['strike' => 23100, 'ce_oi' => 200, 'pe_oi' => 300],
        ]);
        $recorder->ensure($later);

        $this->assertSame(1, OptionChainDailyBaseline::count());
        $b = OptionChainDailyBaseline::firstOrFail();
        $this->assertSame('NIFTY', $b->instrument);
        $this->assertSame('2026-06-11', $b->trade_date->toDateString());
        $this->assertSame($open->id, $b->capture_id);          // first capture, not the later one
        $this->assertSame('23000.0000', $b->opening_atm);
        $this->assertSame('1.50', $b->opening_pcr);            // 150 / 100
    }

    public function test_ignores_failed_captures(): void
    {
        (new DailyBaselineRecorder)->ensure(
            $this->capture('09:15', 23000, 23010, [], 'failed')
        );

        $this->assertSame(0, OptionChainDailyBaseline::count());
    }
}
