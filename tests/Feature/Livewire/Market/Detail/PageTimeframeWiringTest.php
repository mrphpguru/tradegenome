<?php

namespace Tests\Feature\Livewire\Market\Detail;

use App\Livewire\Market\Detail\MarketChart;
use App\Livewire\Market\Detail\MarketDetailPage;
use App\Livewire\Market\Detail\PriceStructureCard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * PD-1 · Page Timeframe wiring — the chart is the page's one timeframe selector; changing it flows
 * through the page to every card. No card has its own selector.
 */
class PageTimeframeWiringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    public function test_the_page_header_selector_owns_the_timeframe(): void
    {
        // The page (its header "Analysis Timeframe" selector) is the single owner + source of truth.
        Livewire::test(MarketDetailPage::class, ['symbol' => 'NIFTY'])
            ->assertSet('timeframe', 'm15')
            ->call('setTimeframe', 'h1')
            ->assertSet('timeframe', 'h1')
            ->assertDispatched('page-timeframe-changed', timeframe: 'h1');
    }

    public function test_the_page_rejects_an_unknown_timeframe(): void
    {
        Livewire::test(MarketDetailPage::class, ['symbol' => 'NIFTY'])
            ->call('setTimeframe', 'banana')
            ->assertSet('timeframe', 'm15');
    }

    public function test_the_chart_consumes_the_page_timeframe_and_reloads(): void
    {
        // The chart is a consumer — it reloads its canvas when the page timeframe changes, and it
        // exposes NO selector of its own.
        Livewire::test(MarketChart::class, ['symbol' => 'NIFTY', 'timeframe' => 'm15'])
            ->dispatch('page-timeframe-changed', timeframe: 'h1')
            ->assertSet('timeframe', 'h1')
            ->assertDispatched('chart-reload');
    }

    public function test_the_price_structure_card_reads_the_page_timeframe(): void
    {
        // The card takes the timeframe as a (reactive) prop and shows it — no selector of its own.
        Livewire::test(PriceStructureCard::class, ['symbol' => 'NIFTY', 'timeframe' => 'h1'])
            ->assertOk()
            ->assertSet('timeframe', 'h1')
            ->assertSee('1 Hour'); // the "Viewing: 1 Hour" label
    }
}
