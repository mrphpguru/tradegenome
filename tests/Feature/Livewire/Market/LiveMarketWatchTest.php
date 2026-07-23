<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Livewire\Market\LiveMarketWatch;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LiveMarketWatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_renders_config_driven_segment_tabs(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(LiveMarketWatch::class)
            ->assertOk()
            ->assertSet('segment', 'Indices')
            ->assertSee('Indices')
            ->assertSee('Commodities')
            ->assertSee('Stocks');
    }

    public function test_switching_segment_shows_that_segments_captured_instruments(): void
    {
        $this->actingAs(User::factory()->create());

        OptionChainCapture::create([
            'underlying' => 'GOLD',
            'exchange' => 'mcx_fo',
            'expiry_date' => CarbonImmutable::now('Asia/Kolkata')->addDays(20)->toDateString(),
            'captured_at' => CarbonImmutable::now('Asia/Kolkata'),
            'future_ref' => 71234.0,
            'source' => 'smartapi',
        ]);

        Livewire::test(LiveMarketWatch::class)
            ->call('setSegment', 'Commodities')
            ->assertSet('segment', 'Commodities')
            ->assertSee('GOLD')
            ->assertSee('71,234.00')
            ->assertSee('detail'); // card links to the detail page
    }

    public function test_unknown_segment_is_rejected(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(LiveMarketWatch::class)
            ->call('setSegment', 'Crypto')
            ->assertSet('segment', 'Indices'); // unchanged
    }
}
