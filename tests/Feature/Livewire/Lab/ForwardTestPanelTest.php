<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\Validation\Models\StrategyDefinition;
use App\Livewire\Lab\ForwardTestPanel;
use App\Livewire\Lab\StrategyLabHome;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

class ForwardTestPanelTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;
    use \Tests\Support\MarketData\SeedsCanonicalInstrument;

    private function seedCloses(array $closes): void
    {
        $this->seedCanonicalInstrument('NIFTY');
        $ts = CarbonImmutable::parse('2026-05-14 09:15:00');
        foreach ($closes as $c) {
            $this->canonicalBarFromLegacyRow([
                'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
                'granularity' => 'm1', 'contract_expiry' => '',
                'ts' => $ts, 'open' => $c, 'high' => $c, 'low' => $c, 'close' => $c, 'volume' => 1000,
            ]);
            $ts = $ts->addMinute();
        }
    }

    private function strategy(): StrategyDefinition
    {
        return StrategyDefinition::create([
            'name' => 'Above10', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'ruleset' => [
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 10]]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 10]]]],
            ],
        ]);
    }

    public function test_runnable_strategy_shows_deploy_form_then_deploys(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses([9, 12, 8, 11, 9]);

        Livewire::test(ForwardTestPanel::class, ['strategy' => $this->strategy()])
            ->assertSee('Deploy Forward Test')
            ->set('deployDate', '2026-05-20')   // baseline from the 05-14 candles
            ->call('deploy')
            ->assertSee('Backtest vs Forward')
            ->assertSee('Snapshot ledger')
            ->assertSee('Open position');

        $this->assertDatabaseCount('forward_tests', 1);
        $this->assertDatabaseCount('forward_test_snapshots', 1);
    }

    public function test_clicking_a_forward_trade_opens_the_chart_inspector(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses([9, 12, 8, 11, 9]); // two completed trades, both post-deploy

        Livewire::test(ForwardTestPanel::class, ['strategy' => $this->strategy()])
            ->set('deployDate', '2026-05-14')
            ->call('deploy')
            ->assertSee('Forward trades')
            ->call('inspect', 0)
            ->assertSet('inspectOpen', true)
            ->assertSee('Strategy state at entry')   // the shared Trade Inspector modal
            ->assertSee('Entry conditions')
            ->assertSee('Adjust Strategy Rules');
    }

    public function test_home_lists_the_active_forward_test(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->seedCloses([9, 12, 8, 11, 9]);
        $strategy = $this->strategy();

        Livewire::test(ForwardTestPanel::class, ['strategy' => $strategy])
            ->set('deployDate', '2026-05-20')
            ->call('deploy');

        Livewire::test(StrategyLabHome::class)
            ->assertSee('Active Forward Tests')
            ->assertSee('Above10')
            ->assertSee('vs Backtest');
    }

    public function test_home_shows_multiple_active_forward_tests(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses([9, 12, 8, 11, 9]);

        $a = $this->strategy();
        $b = StrategyDefinition::create([
            'name' => 'Above11', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'ruleset' => [
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 11]]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 11]]]],
            ],
        ]);

        foreach ([$a, $b] as $s) {
            Livewire::test(ForwardTestPanel::class, ['strategy' => $s])->set('deployDate', '2026-05-20')->call('deploy');
        }

        Livewire::test(StrategyLabHome::class)
            ->assertSee('Active Forward Tests')
            ->assertSee('2 running')
            ->assertSee('Above10')
            ->assertSee('Above11');
    }

    public function test_deployed_test_can_be_paused_and_stopped_from_the_panel(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses([9, 12, 8, 11, 9]);
        $strategy = $this->strategy();

        $component = Livewire::test(ForwardTestPanel::class, ['strategy' => $strategy])
            ->set('deployDate', '2026-05-20')
            ->call('deploy')
            ->assertSee('Pause')
            ->call('pause')
            ->assertSee('Resume');

        $this->assertDatabaseHas('forward_tests', ['strategy_definition_id' => $strategy->id, 'status' => 'paused']);

        $component->call('stopTest');
        $this->assertDatabaseHas('forward_tests', ['strategy_definition_id' => $strategy->id, 'status' => 'stopped']);
    }

    public function test_panel_is_ownership_scoped(): void
    {
        $owner = User::factory()->create();
        $strategy = $this->strategy();
        $strategy->update(['created_by' => $owner->id]);

        $this->actingAs(User::factory()->create());

        Livewire::test(ForwardTestPanel::class, ['strategy' => $strategy])->assertForbidden();
    }
}
