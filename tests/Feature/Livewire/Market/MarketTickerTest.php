<?php

namespace Tests\Feature\Livewire\Market;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Livewire\Market\MarketTicker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\TestCase;

class MarketTickerTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function capture(string $underlying, float $futureRef, string $at): void
    {
        OptionChainCapture::create([
            'underlying' => $underlying, 'exchange' => 'nse_fo', 'expiry_date' => '2026-07-30',
            'captured_at' => $at, 'future_ref' => $futureRef, 'future_oi' => 0,
            'atm_strike' => $futureRef, 'leg_count' => 0, 'status' => 'ok', 'source' => 'kotak',
        ]);
    }

    public function test_shows_latest_price_and_day_change_per_instrument(): void
    {
        Cache::flush();
        Carbon::setTestNow('2026-07-13 15:00:00'); // IST-safe window for "today"

        // Day open then a later, higher print → +10% on the day.
        $this->capture('NIFTY', 100.0, '2026-07-13 09:16:00');
        $this->capture('NIFTY', 110.0, '2026-07-13 14:59:00');

        Livewire::test(MarketTicker::class)
            ->assertSee('NIFTY')
            ->assertSee('110.00')   // latest price
            ->assertSee('10.00%')   // day change vs open
            ->assertViewHas('items', fn ($items) => $items[0]['symbol'] === 'NIFTY'
                && $items[0]['price'] === 110.0
                && round($items[0]['changePct'], 2) === 10.0);
    }

    public function test_skips_instruments_with_no_capture(): void
    {
        Cache::flush();
        Carbon::setTestNow('2026-07-13 15:00:00');
        $this->capture('BANKNIFTY', 50000.0, '2026-07-13 09:16:00');

        Livewire::test(MarketTicker::class)
            ->assertSee('BANKNIFTY')
            ->assertDontSee('CRUDEOIL')
            ->assertViewHas('items', fn ($items) => count($items) === 1);
    }
}
