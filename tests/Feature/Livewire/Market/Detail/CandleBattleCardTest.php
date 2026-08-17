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

    public function test_default_is_one_focus_fight_matching_the_page_timeframe(): void
    {
        Livewire::test(CandleBattleCard::class, ['symbol' => 'NIFTY', 'timeframe' => 'm15'])
            ->assertOk()
            ->assertSee('Candle Battle')
            ->assertSee('Preview — hardcoded sample. Not live market data.')
            ->assertSee('Working Bias')
            ->assertSee('Bullish')
            ->assertSee('Focus fight · 15M')
            ->assertSee('Buyers winning')
            ->assertSee('11:00')
            ->assertSee('Bullish thesis · 15M confirming')
            ->assertDontSee('Buyers gaining')
            ->assertDontSee('BUY')
            ->assertDontSee('SELL');
    }

    public function test_compare_adds_and_removes_extra_fight_rows_without_buy_sell(): void
    {
        Livewire::test(CandleBattleCard::class, ['symbol' => 'NIFTY', 'timeframe' => 'm15'])
            ->call('toggleCompare', 'm5')
            ->assertSee('Buyers gaining')
            ->assertSee('Confirming')
            ->call('toggleCompare', 'm1')
            ->assertSee('Sellers winning')
            ->assertSee('Challenged')
            ->assertSee('Bullish thesis · 15M confirming · 5M confirming · 1M challenged')
            ->call('toggleCompare', 'm1')
            ->assertDontSee('Sellers winning')
            ->assertDontSee('BUY')
            ->assertDontSee('SELL');
    }

    public function test_compare_cannot_turn_off_the_page_focus_timeframe(): void
    {
        Livewire::test(CandleBattleCard::class, ['symbol' => 'NIFTY', 'timeframe' => 'm15'])
            ->call('toggleCompare', 'm15')
            ->assertSet('compare', [])
            ->assertSee('Focus fight · 15M');
    }

    public function test_it_sits_on_the_market_detail_page_above_the_chart(): void
    {
        Livewire::test(MarketDetailPage::class, ['symbol' => 'NIFTY'])
            ->assertOk()
            ->assertSee('Candle Battle')
            ->assertSee('Compare');
    }
}
