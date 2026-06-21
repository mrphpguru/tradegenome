<?php

namespace Tests\Feature\Domain\MarketData\Liquidity;

use App\Domain\MarketData\Liquidity\Providers\OiMigrationChainSnapshotProvider;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use App\Domain\MarketData\Services\OptionChainMigration;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LE-1B Problem 3 — the chain snapshot must align to the candle timestamp: the latest
 * capture at or before `asOf`, NOT "latest available".
 */
class ChainTimeAlignmentTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $time, float $atm): OptionChainCapture
    {
        $c = OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => CarbonImmutable::parse("2026-06-11 {$time}", 'Asia/Kolkata')->setTimezone('UTC'),
            'future_ref' => $atm, 'atm_strike' => $atm, 'leg_count' => 8, 'status' => 'ok', 'source' => 'kotak',
        ]);
        $c->strikes()->createMany([
            ['strike' => 90, 'ce_oi' => 50, 'pe_oi' => 300],
            ['strike' => 100, 'ce_oi' => 100, 'pe_oi' => 150],
            ['strike' => 110, 'ce_oi' => 300, 'pe_oi' => 80],
            ['strike' => 120, 'ce_oi' => 80, 'pe_oi' => 40],
        ]);

        return $c->load('strikes');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $open = $this->capture('09:15', 100);
        OptionChainDailyBaseline::create([
            'instrument' => 'TIDX', 'trade_date' => '2026-06-11', 'capture_id' => $open->id,
            'opening_spot' => 100, 'opening_atm' => 100, 'opening_pcr' => 1.0, 'captured_at' => $open->captured_at,
        ]);
        $this->capture('10:00', 105);
        $this->capture('11:00', 108);
    }

    private function provider(): OiMigrationChainSnapshotProvider
    {
        return new OiMigrationChainSnapshotProvider(new OptionChainMigration);
    }

    private function ist(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse("2026-06-11 {$time}", 'Asia/Kolkata')->setTimezone('UTC');
    }

    public function test_picks_the_capture_at_or_before_asof_not_the_latest(): void
    {
        $snap = $this->provider()->forInstrument('TIDX', $this->ist('10:30'));

        $this->assertNotNull($snap);
        // 10:00 capture is the latest at/before 10:30 — NOT the 11:00 "latest available".
        $this->assertSame($this->ist('10:00')->toDateTimeString(), $snap->capturedAt->setTimezone('UTC')->toDateTimeString());
    }

    public function test_later_asof_advances_to_the_later_capture(): void
    {
        $snap = $this->provider()->forInstrument('TIDX', $this->ist('11:30'));

        $this->assertSame($this->ist('11:00')->toDateTimeString(), $snap->capturedAt->setTimezone('UTC')->toDateTimeString());
    }

    public function test_falls_back_to_earliest_when_asof_precedes_all_captures(): void
    {
        $snap = $this->provider()->forInstrument('TIDX', $this->ist('08:00'));

        $this->assertSame($this->ist('09:15')->toDateTimeString(), $snap->capturedAt->setTimezone('UTC')->toDateTimeString());
    }
}
