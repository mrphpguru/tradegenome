<?php

namespace Tests\Feature\Admin;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Livewire\Analyst\OptionsIntelligenceAnalyst;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OptionsIntelligenceAnalystRenderTest extends TestCase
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

    public function test_the_glance_surface_renders_for_a_captured_session(): void
    {
        $this->minute('09:15:00', 81480, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            82000 => ['pe' => 30000, 'ce' => 90000],
        ]);
        $this->minute('14:00:00', 81500, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            82000 => ['pe' => 30000, 'ce' => 90000],
        ]);

        $this->actingAs(User::factory()->create());

        Livewire::test(OptionsIntelligenceAnalyst::class, ['underlying' => 'SENSEX', 'date' => '2026-07-16'])
            ->assertOk()
            ->assertSee("Analyst's Take", escape: false)
            ->assertSee('Structure Map')
            ->assertSee('The Facts')
            ->assertSee('boxed between 81,000')
            ->assertSee('Structure Age');
    }

    public function test_opening_the_migration_modal_renders_the_capital_heatmap(): void
    {
        $this->minute('13:30:00', 81480, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            82000 => ['pe' => 30000, 'ce' => 90000],
        ]);
        // 82000 call OI builds into the close, becoming the destination.
        $this->minute('14:00:00', 81500, 81500, [
            81000 => ['pe' => 120000, 'ce' => 40000],
            82000 => ['pe' => 30000, 'ce' => 140000],
        ]);

        $this->actingAs(User::factory()->create());

        Livewire::test(OptionsIntelligenceAnalyst::class, ['underlying' => 'SENSEX', 'date' => '2026-07-16'])
            ->assertDontSee('Capital Migration Heatmap')   // closed by default — off the poll path
            ->call('openMigration')
            ->assertOk()
            ->assertSee('Capital Migration Heatmap')
            ->assertSee('Current Destination')
            ->assertSee('Movement Speed')
            ->assertSee('Timeline')
            ->assertSee('Full Day')
            ->assertSee('Future')
            ->assertSee('82,000')
            ->call('closeMigration')
            ->assertDontSee('Capital Migration Heatmap');
    }
}
