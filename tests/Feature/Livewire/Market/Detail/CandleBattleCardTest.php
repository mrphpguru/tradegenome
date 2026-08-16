<?php

namespace Tests\Feature\Livewire\Market\Detail;

use App\Livewire\Market\Detail\CandleBattleCard;
use App\Livewire\Market\Detail\MarketDetailPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CandleBattleCardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_it_renders_the_hardcoded_preview_not_a_signal(): void
    {
        Livewire::test(CandleBattleCard::class, ['symbol' => 'NIFTY', 'timeframe' => 'm1'])
            ->assertOk()
            ->assertSee('Candle Battle')
            ->assertSee('Preview — hardcoded sample. Not live market data.')
            ->assertSee('Buyers winning')
            ->assertSee('Bullish')
            ->assertSee('Confirming')
            ->assertSee('09:15')
            ->assertSee('09:24')
            ->assertSee('1M')
            ->assertDontSee('BUY')
            ->assertDontSee('SELL');
    }

    public function test_it_sits_on_the_market_detail_page_above_the_chart(): void
    {
        Livewire::test(MarketDetailPage::class, ['symbol' => 'NIFTY'])
            ->assertOk()
            ->assertSee('Candle Battle')
            ->assertSee('Preview — hardcoded sample. Not live market data.');
    }
}
