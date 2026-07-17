<?php

namespace Tests\Feature\Domain\Analyst;

use App\Domain\Analyst\OptionsIntelligence\OptionStructureReplay;
use App\Domain\MarketData\Models\OptionChainCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StructureGlanceProjectorTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<int|float, array{pe: int, ce: int}>  $strikes */
    private function minute(string $time, float $spot, float $atm, array $strikes): void
    {
        $capture = OptionChainCapture::create([
            'underlying' => 'SENSEX', 'exchange' => 'bse_fo', 'expiry_date' => '2026-07-16',
            'captured_at' => "2026-07-16 {$time}", 'future_ref' => $spot, 'atm_strike' => $atm,
            'leg_count' => count($strikes) * 2, 'status' => 'ok', 'source' => 'kotak',
        ]);
        foreach ($strikes as $strike => $oi) {
            $capture->strikes()->create([
                'strike' => $strike, 'ce_oi' => $oi['ce'], 'pe_oi' => $oi['pe'],
                'ce_ltp' => 10, 'pe_ltp' => 10, 'ce_volume' => 0, 'pe_volume' => 0,
            ]);
        }
    }

    public function test_current_structure_reads_the_box_from_the_last_minute(): void
    {
        $this->minute('09:15:00', 81480, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            81500 => ['pe' => 30000, 'ce' => 20000],
            82000 => ['pe' => 30000, 'ce' => 90000],
        ]);
        // Later minute: spot at mid-range, walls unchanged.
        $this->minute('14:00:00', 81500, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            81500 => ['pe' => 30000, 'ce' => 20000],
            82000 => ['pe' => 30000, 'ce' => 90000],
        ]);

        $current = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16')->current;

        $this->assertNotNull($current);
        $this->assertSame(81000.0, $current->support['strike']);
        $this->assertSame(82000.0, $current->resistance['strike']);
        $this->assertSame(1000, $current->rangeWidth);
        $this->assertEqualsWithDelta(50.0, $current->positionPct, 0.1);
        $this->assertSame(500, $current->supportDistance);   // spot - support
        $this->assertSame(500, $current->resistanceDistance); // resistance - spot
        $this->assertStringContainsString('boxed between 81,000', $current->take);
        $this->assertStringContainsString('mid-range', $current->take);
    }

    public function test_it_counts_structural_changes_and_reports_ceiling_migration(): void
    {
        // Call leader starts at 82,500…
        $this->minute('09:15:00', 81480, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            82500 => ['pe' => 20000, 'ce' => 100000],
        ]);
        // …then migrates down to 82,000 (a call_wall_change), ceiling lowering.
        $this->minute('12:00:00', 81480, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            82000 => ['pe' => 20000, 'ce' => 130000],
            82500 => ['pe' => 20000, 'ce' => 100000],
        ]);

        $current = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16')->current;

        $this->assertSame(82000.0, $current->resistance['strike']);
        $this->assertSame('lower', $current->ceilingTrend);
        $this->assertSame(82500.0, $current->ceilingFrom);
        $this->assertSame(1, $current->counters['resistance']);
        $this->assertStringContainsString('migrated lower', $current->take);
    }

    public function test_map_rows_are_positioned_on_a_shared_strike_axis(): void
    {
        $this->minute('09:15:00', 81500, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            82000 => ['pe' => 30000, 'ce' => 90000],
        ]);

        $current = (new OptionStructureReplay)->forSession('SENSEX', '2026-07-16')->current;

        $kinds = array_column($current->mapRows, 'kind');
        $this->assertContains('put', $kinds);
        $this->assertContains('call', $kinds);
        $this->assertContains('spot', $kinds);
        // Higher strikes sit nearer the top (smaller topPct) than lower strikes.
        $rows = collect($current->mapRows)->keyBy('strike');
        $this->assertLessThan($rows[81000.0]['topPct'], $rows[82000.0]['topPct']);
        // Every row is within the 0–100% axis.
        foreach ($current->mapRows as $row) {
            $this->assertGreaterThanOrEqual(0, $row['topPct']);
            $this->assertLessThanOrEqual(100, $row['topPct']);
        }
    }
}
