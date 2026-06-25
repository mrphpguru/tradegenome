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
}
