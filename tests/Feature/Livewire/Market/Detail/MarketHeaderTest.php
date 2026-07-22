<?php

namespace Tests\Feature\Livewire\Market\Detail;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use App\Livewire\Market\Detail\MarketHeader;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MarketHeaderTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $time, float $future): OptionChainCapture
    {
        return OptionChainCapture::create([
            'underlying' => 'NIFTY', 'exchange' => 'nse_fo', 'expiry_date' => '2026-07-28',
            'captured_at' => CarbonImmutable::parse("2026-07-22 {$time}", 'Asia/Kolkata')->setTimezone('UTC'),
            'future_ref' => $future, 'atm_strike' => round($future / 50) * 50,
            'leg_count' => 2, 'status' => 'ok', 'source' => 'kotak',
        ]);
    }

    public function test_it_renders_live_price_change_and_exchange(): void
    {
        $open = $this->capture('09:15', 23900);
        OptionChainDailyBaseline::create([
            'instrument' => 'NIFTY', 'trade_date' => '2026-07-22', 'capture_id' => $open->id,
            'opening_spot' => 23900, 'opening_atm' => 23900, 'opening_pcr' => 1.0, 'captured_at' => $open->captured_at,
        ]);
        $this->capture('10:30', 24050);

        Livewire::test(MarketHeader::class, ['symbol' => 'NIFTY'])
            ->assertSee('NIFTY')
            ->assertSee('24,050.00')          // live price (front-month future)
            ->assertSee('+150.00')            // change vs the opening capture
            ->assertSee('NSE')                // exchange
            ->assertSee('28 Jul');            // context expiry
    }

    public function test_it_polls_for_live_refresh(): void
    {
        $this->capture('10:30', 24050);

        // wire:poll is the live mechanism — the root must carry it.
        Livewire::test(MarketHeader::class, ['symbol' => 'NIFTY'])
            ->assertSeeHtml('wire:poll.15s');
    }

    public function test_it_shows_placeholders_when_there_is_no_capture(): void
    {
        Livewire::test(MarketHeader::class, ['symbol' => 'NIFTY'])
            ->assertSee('NIFTY')
            ->assertSee('Not connected')
            ->assertSee('Collecting...');
    }
}
