<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Livewire\Market\CaptureBrowser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CaptureBrowserTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $underlying, string $source, array $strikes = []): OptionChainCapture
    {
        $capture = OptionChainCapture::create([
            'underlying' => $underlying, 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => CarbonImmutable::parse('2026-06-20 10:00', 'Asia/Kolkata'),
            'future_ref' => 100, 'future_oi' => 0, 'atm_strike' => 100, 'leg_count' => count($strikes) * 2,
            'status' => 'ok', 'source' => $source,
        ]);
        foreach ($strikes as $k) {
            $capture->strikes()->create(['strike' => $k, 'ce_oi' => 4242, 'ce_ltp' => 1, 'ce_volume' => 0, 'pe_oi' => 99, 'pe_ltp' => 2, 'pe_volume' => 0]);
        }

        return $capture;
    }

    public function test_lists_captures_and_filters_by_source(): void
    {
        $this->capture('NIFTY', 'kotak');
        $this->capture('CRUDEOIL', 'smartapi');

        Livewire::test(CaptureBrowser::class)
            ->assertSee('NIFTY')
            ->assertSee('CRUDEOIL')
            ->set('source', 'smartapi')
            // assert the filtered query, not the rendered text (filter dropdowns list all values)
            ->assertViewHas('captures', fn ($p) => $p->pluck('underlying')->all() === ['CRUDEOIL']);
    }

    public function test_inspecting_a_capture_shows_its_strike_grid(): void
    {
        $capture = $this->capture('NIFTY', 'kotak', [23400, 23500]);

        Livewire::test(CaptureBrowser::class)
            ->assertDontSee('4,242')
            ->call('inspect', $capture->id)
            ->assertSee('4,242')        // a strike's CE OI rendered in the detail grid
            ->call('closeDetail')
            ->assertDontSee('4,242');
    }

    public function test_inspect_renders_the_oi_profile_summary_and_pcr(): void
    {
        // ce_oi 4242, pe_oi 99 per strike → PCR = (99*3)/(4242*3) = 0.02
        $capture = $this->capture('NIFTY', 'kotak', [23400, 23500, 23600]);

        Livewire::test(CaptureBrowser::class)
            ->call('inspect', $capture->id)
            ->assertSeeText('PCR (OI)')
            ->assertSeeText('Resistance · max CE')
            ->assertSeeText('Support · max PE')
            ->assertSeeText('0.02'); // PCR value
    }
}
