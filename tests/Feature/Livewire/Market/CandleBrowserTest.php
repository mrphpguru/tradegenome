<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\Dataset\Models\MarketCandle;
use App\Livewire\Market\CandleBrowser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CandleBrowserTest extends TestCase
{
    use RefreshDatabase;

    private function candle(string $instrument, string $source): void
    {
        MarketCandle::create([
            'instrument' => $instrument, 'segment' => 'nse_fo', 'source' => $source,
            'granularity' => 'FIVE_MINUTE', 'contract_expiry' => '', 'ts' => '2026-06-20 10:00:00',
            'open' => 100, 'high' => 105, 'low' => 99, 'close' => 104, 'volume' => 1000, 'oi' => 5000,
        ]);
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
            MarketCandle::create([
                'instrument' => $instrument, 'segment' => 'nse_fo', 'source' => 'smartapi',
                'granularity' => 'FIVE_MINUTE', 'contract_expiry' => '', 'ts' => '2026-06-20 10:00:00',
                'open' => $close, 'high' => $close, 'low' => $close, 'close' => $close, 'volume' => 1, 'oi' => 1,
            ]);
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
            ->call('sortBy', 'close; drop table market_candles')
            ->assertSet('sort', 'ts')
            ->assertViewHas('candles', fn ($p) => $p->count() === 1);
    }
}
