<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Services\KotakScripMasterImporter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 7 Dec 2026: re-issued contracts' old rows stay in instrument_master; a resync retires them (never deletes). */
class KotakRetireMissingTest extends TestCase
{
    use RefreshDatabase;

    private function row(string $token, string $at, string $seg = 'bse_fo'): void
    {
        InstrumentMaster::query()->insert(['source' => 'kotak', 'exchange' => $seg, 'instrument_token' => $token,
            'symbol' => "SENSEX26DEC{$token}CE", 'name' => 'SENSEX', 'expiry_date' => '2026-12-31', 'strike_price' => 84000,
            'option_type' => 'CE', 'is_active' => true, 'created_at' => $at, 'updated_at' => $at]);
    }

    public function test_rows_missing_from_todays_file_become_inactive_and_stay(): void
    {
        $this->row('OLD1', '2026-06-07 13:14:21');
        $this->row('OLD2', '2026-06-07 13:14:21');
        $start = CarbonImmutable::parse('2026-12-07 03:22:00');
        foreach (['NEW1', 'NEW2', 'NEW3', 'NEW4'] as $t) {
            $this->row($t, '2026-12-07 03:22:37');
        }
        $this->row('MCX1', '2026-06-07 13:14:21', 'mcx_fo');  // another segment: untouched
        InstrumentMaster::query()->insert(['source' => 'kotak', 'exchange' => 'bse_fo', 'instrument_token' => 'EXPIRED',
            'symbol' => 'SENSEX26NOV84000CE', 'name' => 'SENSEX', 'expiry_date' => '2026-11-26', 'strike_price' => 84000,
            'option_type' => 'CE', 'is_active' => true, 'created_at' => '2026-06-07', 'updated_at' => '2026-06-07']);  // history: kept

        $retired = (new KotakScripMasterImporter)->retireMissing('bse_fo', $start, 4);

        $this->assertSame(2, $retired);
        $this->assertSame(7, InstrumentMaster::query()->where('exchange', 'bse_fo')->count(), 'never deleted');
        $this->assertSame(['EXPIRED', 'NEW1', 'NEW2', 'NEW3', 'NEW4'], InstrumentMaster::query()->where('exchange', 'bse_fo')
            ->where('is_active', true)->orderBy('instrument_token')->pluck('instrument_token')->all());
        $this->assertTrue((bool) InstrumentMaster::query()->where('instrument_token', 'MCX1')->value('is_active'));
    }

    public function test_a_short_file_retires_nothing(): void
    {
        foreach (range(1, 10) as $i) {
            $this->row("OLD{$i}", '2026-06-07 13:14:21');
        }

        $this->assertNull((new KotakScripMasterImporter)->retireMissing('bse_fo', CarbonImmutable::parse('2026-12-07 03:22:00'), 3));
        $this->assertSame(10, InstrumentMaster::query()->where('is_active', true)->count());
    }
}
