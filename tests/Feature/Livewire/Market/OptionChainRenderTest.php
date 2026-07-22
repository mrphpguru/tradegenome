<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Livewire\Market\OptionChain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OptionChainRenderTest extends TestCase
{
    use RefreshDatabase;

    private function seedNifty(): void
    {
        $capture = OptionChainCapture::create([
            'underlying' => 'NIFTY', 'exchange' => 'nse_fo', 'expiry_date' => '2026-07-21',
            'captured_at' => '2026-07-20 07:30:00', 'future_ref' => 24050, 'atm_strike' => 24000,
            'leg_count' => 6, 'status' => 'ok', 'source' => 'kotak',
        ]);
        foreach ([23900 => [180.0, 20.0], 24000 => [120.0, 60.0], 24100 => [70.0, 120.0]] as $strike => [$ce, $pe]) {
            $capture->strikes()->create([
                'strike' => $strike, 'ce_oi' => 1000000, 'ce_ltp' => $ce, 'ce_volume' => 500,
                'pe_oi' => 1000000, 'pe_ltp' => $pe, 'pe_volume' => 500,
            ]);
        }
    }

    public function test_renders_the_chain_grid_for_a_captured_underlying(): void
    {
        $this->seedNifty();

        Livewire::actingAs(User::factory()->create())
            ->test(OptionChain::class)
            ->assertOk()
            ->assertSee('Option Chain')
            ->assertSee('24,000')
            ->assertSee('Calls (CE)')
            ->assertSee('Puts (PE)');
    }

    public function test_switching_underlying_resets_expiry(): void
    {
        $this->seedNifty();

        Livewire::actingAs(User::factory()->create())
            ->test(OptionChain::class)
            ->set('expiry', '2026-07-21')
            ->call('setUnderlying', 'BANKNIFTY')
            ->assertSet('underlying', 'BANKNIFTY')
            ->assertSet('expiry', null);
    }
}
