<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\MarketData\Structure\Strategy\CreateStrategyFromPlaybook;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Livewire\Lab\PlaybookSource;
use App\Livewire\Lab\StructureBacktestPanel;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Phase A (todo): a House Playbook is a *source* that creates a normal Strategy Factory strategy —
 * no parallel module. The created strategy is fact-based and backtests through the detail's Backtest
 * tab via the fact engine.
 */
class PlaybookIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_a_strategy_from_a_playbook(): void
    {
        $user = User::factory()->create();
        $s = app(CreateStrategyFromPlaybook::class)->create('bos_fvg_momentum', 'NIFTY', 'm5', $user);

        $this->assertSame($user->id, $s->created_by);
        $this->assertSame(['NIFTY'], $s->instrument_scope);
        $this->assertSame('m5', $s->timeframe);
        $this->assertSame('structure_smc', $s->metadata_json['family']);
        $this->assertSame('bullish', $s->metadata_json['structure']['direction']);
        $this->assertSame('bos_fvg_momentum', $s->metadata_json['from_playbook']);
        $this->assertNotEmpty($s->metadata_json['structure']['entry']);
    }

    public function test_playbook_source_creates_and_redirects_into_the_factory(): void
    {
        $this->actingAs($user = User::factory()->create());

        Livewire::test(PlaybookSource::class)
            ->set('symbol', 'BANKNIFTY')->set('timeframe', 'm15')
            ->call('use', 'bullish_ob_retest')
            ->assertRedirect();

        $s = StrategyDefinition::where('created_by', $user->id)->firstOrFail();
        $this->assertSame('bullish_ob_retest', $s->metadata_json['from_playbook']);
        $this->assertSame(['BANKNIFTY'], $s->instrument_scope);
        $this->assertStringContainsString('Order Block Retest', $s->name);
    }

    public function test_backtest_panel_mounts_for_a_fact_strategy_and_reports_missing_data(): void
    {
        $this->actingAs($user = User::factory()->create());
        $s = app(CreateStrategyFromPlaybook::class)->create('bos_fvg_momentum', 'NIFTY', 'm5', $user);

        Livewire::test(StructureBacktestPanel::class, ['strategy' => $s])
            ->assertSet('symbol', 'NIFTY')
            ->assertSet('factCount', 0)
            ->call('run')
            ->assertSet('error', fn ($e) => is_string($e) && str_contains($e, 'No candles'));
    }
}
