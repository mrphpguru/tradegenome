<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Services\OptionChainGridBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OptionChainGridBuilderTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Persist one captured minute. $strikes = [strike => [ceOi, ceLtp, peOi, peLtp]].
     *
     * @param  array<int, array{0:int,1:float,2:int,3:float}>  $strikes
     */
    private function capture(string $time, float $future, float $atm, array $strikes): OptionChainCapture
    {
        $capture = OptionChainCapture::create([
            'underlying' => 'NIFTY', 'exchange' => 'nse_fo', 'expiry_date' => '2026-07-21',
            'captured_at' => "2026-07-20 {$time}", 'future_ref' => $future, 'atm_strike' => $atm,
            'leg_count' => count($strikes) * 2, 'status' => 'ok', 'source' => 'kotak',
        ]);
        foreach ($strikes as $strike => [$ceOi, $ceLtp, $peOi, $peLtp]) {
            $capture->strikes()->create([
                'strike' => $strike, 'ce_oi' => $ceOi, 'ce_ltp' => $ceLtp, 'ce_volume' => $ceOi,
                'pe_oi' => $peOi, 'pe_ltp' => $peLtp, 'pe_volume' => $peOi,
            ]);
        }

        return $capture;
    }

    private function seedTwoCaptures(): void
    {
        // Day-open capture (reference for % change).
        $this->capture('04:00:00', 24000, 24000, [
            23900 => [1000000, 180.0, 500000, 20.0],
            24000 => [2000000, 120.0, 2000000, 60.0],
            24100 => [500000, 70.0, 1000000, 120.0],
        ]);
        // Latest capture — OI grows on the CE 24100 wall, PE 23900 support.
        $this->capture('07:30:00', 24050, 24000, [
            23900 => [1100000, 175.0, 900000, 15.0],
            24000 => [2200000, 130.0, 2100000, 55.0],
            24100 => [1500000, 78.0, 1050000, 128.0],
        ]);
    }

    public function test_builds_latest_view_with_derived_columns(): void
    {
        $this->seedTwoCaptures();

        $view = app(OptionChainGridBuilder::class)->build('NIFTY', '2026-07-21', 'all', null);

        $this->assertNotNull($view);
        $this->assertSame('NIFTY', $view->underlying);
        $this->assertSame(24050.0, $view->spot);
        $this->assertSame(24000.0, $view->atmStrike);
        $this->assertCount(3, $view->rows);

        $atm = $view->rows->firstWhere('isAtm', true);
        $this->assertNotNull($atm);
        $this->assertSame(24000.0, $atm->strike);
        // PCR at ATM = pe_oi / ce_oi = 2.1M / 2.2M.
        $this->assertEqualsWithDelta(2100000 / 2200000, $atm->pcr, 1e-6);
        // IV/Delta solved for the ATM strike.
        $this->assertNotNull($atm->ceIv);
        $this->assertNotNull($atm->ceDelta);

        // OI change % on the 24100 call vs day-open: (1.5M - 0.5M)/0.5M = +200%.
        $ce24100 = $view->rows->firstWhere('strike', 24100.0);
        $this->assertEqualsWithDelta(200.0, $ce24100->ceOiChangePct, 1e-6);
    }

    public function test_change_columns_blank_without_reference_capture(): void
    {
        // Only one capture in the day → no day-open reference.
        $this->capture('07:30:00', 24050, 24000, [
            24000 => [2200000, 130.0, 2100000, 55.0],
        ]);

        $view = app(OptionChainGridBuilder::class)->build('NIFTY', '2026-07-21', 'all', null);

        $this->assertNotNull($view);
        $this->assertNull($view->referenceAt);
        $this->assertNull($view->rows->first()->ceOiChangePct);
    }

    public function test_historical_snapshot_resolves_the_capture_at_or_before_the_instant(): void
    {
        $this->seedTwoCaptures();

        // 04:00 UTC = 09:30 IST — before the 07:30 UTC (13:00 IST) capture, so we get the day-open one.
        $view = app(OptionChainGridBuilder::class)->build('NIFTY', '2026-07-21', 'all', '2026-07-20T10:00');

        $this->assertNotNull($view);
        $this->assertSame(24000.0, $view->spot); // the 04:00 capture's future_ref
    }

    public function test_band_limits_rows_around_atm(): void
    {
        // 5 strikes, ATM in the middle; band=1 → 3 rows.
        $this->capture('07:30:00', 24000, 24000, [
            23800 => [100, 250.0, 100, 5.0],
            23900 => [100, 180.0, 100, 12.0],
            24000 => [100, 120.0, 100, 60.0],
            24100 => [100, 70.0, 100, 120.0],
            24200 => [100, 35.0, 100, 200.0],
        ]);

        $view = app(OptionChainGridBuilder::class)->build('NIFTY', '2026-07-21', '1', null);

        $this->assertCount(3, $view->rows);
        $this->assertSame([23900.0, 24000.0, 24100.0], $view->rows->pluck('strike')->all());
    }
}
