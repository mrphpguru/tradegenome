<?php

namespace Tests\Feature\Livewire\Market;

use App\Livewire\Market\CandleBrowser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

class CandleBrowserTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;

    private function candle(string $instrument, string $source): void
    {
        $this->canonicalBar($instrument, 'm1', '2026-06-20 04:30:00', 100, 105, 99, 104, 1000, 5000, $source);
    }

    public function test_lists_candles_and_filters_by_source(): void
    {
        $this->candle('NIFTY', 'smartapi');
        $this->candle('BANKNIFTY', 'dhan');

        Livewire::test(CandleBrowser::class)
            ->assertSee('NIFTY')
            ->assertSee('BANKNIFTY')
            ->set('source', 'dhan')
            ->assertViewHas('candles', fn ($p) => $p->pluck('instrument')->all() === ['BANKNIFTY']);
    }

    public function test_filters_by_instrument(): void
    {
        $this->candle('NIFTY', 'smartapi');
        $this->candle('CRUDEOIL', 'smartapi');

        Livewire::test(CandleBrowser::class)
            ->set('instrument', 'CRUDEOIL')
            ->assertViewHas('candles', fn ($p) => $p->pluck('instrument')->all() === ['CRUDEOIL']);
    }

    public function test_sort_by_toggles_direction_and_orders_results(): void
    {
        foreach (['LOW' => 10, 'HIGH' => 90, 'MID' => 50] as $instrument => $close) {
            $this->canonicalBar($instrument, 'm1', '2026-06-20 04:30:00', $close, $close, $close, $close, 1, 1);
        }

        // First click sorts ascending by close…
        $component = Livewire::test(CandleBrowser::class)
            ->call('sortBy', 'close')
            ->assertSet('sort', 'close')
            ->assertSet('dir', 'asc')
            ->assertViewHas('candles', fn ($p) => $p->pluck('instrument')->all() === ['LOW', 'MID', 'HIGH']);

        // …clicking the same column again flips to descending.
        $component->call('sortBy', 'close')
            ->assertSet('dir', 'desc')
            ->assertViewHas('candles', fn ($p) => $p->pluck('instrument')->all() === ['HIGH', 'MID', 'LOW']);
    }

    public function test_sort_column_is_whitelisted(): void
    {
        $this->candle('NIFTY', 'smartapi');

        // An unknown column must be ignored (no SQL injection) and fall back to the ts default.
        Livewire::test(CandleBrowser::class)
            ->call('sortBy', 'close; drop table instrument_bars')
            ->assertSet('sort', 'ts')
            ->assertViewHas('candles', fn ($p) => $p->count() === 1);
    }
}
