<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\Validation\Models\StrategyDefinition;
use App\Livewire\Lab\BacktestWorkspace;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

class BacktestWorkspaceTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;
    use \Tests\Support\MarketData\SeedsCanonicalInstrument;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCanonicalInstrument('NIFTY');
    }

    /** One completed EMA 2 trade once the library EMA is warm (5 × 2 candles: used from the 10th close). */
    private const CLOSES = [10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 15, 30, 31, 20, 19];

    private function seedCloses(array $closes): void
    {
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

    private function strategy(array $metadata = []): StrategyDefinition
    {
        return StrategyDefinition::create([
            'name' => 'EMA2', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'metadata_json' => $metadata,
            'ruleset' => [
                'indicators' => ['ema2' => ['fn' => 'ema', 'input' => 'close', 'period' => 2]],
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema2']]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema2']]]],
            ],
        ]);
    }

    public function test_an_m5_strategy_backtests_by_resampling_the_stored_1min_data(): void
    {
        $this->actingAs(User::factory()->create());

        // Only 1-minute candles are stored. An m5 strategy must still backtest — by resampling.
        $ts = CarbonImmutable::parse('2026-05-14 09:15:00');
        foreach ([10, 10, 11, 12, 13, 9, 8, 7, 14, 15] as $c) {
            $this->canonicalBarFromLegacyRow([
                'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
                'granularity' => 'm1', 'contract_expiry' => '',
                'ts' => $ts, 'open' => $c, 'high' => $c, 'low' => $c, 'close' => $c, 'volume' => 1000,
            ]);
            $ts = $ts->addMinute();
        }

        $strategy = StrategyDefinition::create([
            'name' => 'Above10 m5', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm5', 'created_by' => null,
            'metadata_json' => [],
            'ruleset' => [
                'indicators' => [],
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 10]]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 10]]]],
            ],
        ]);

        Livewire::test(BacktestWorkspace::class, ['strategy' => $strategy])
            ->set('granularity', 'm5')
            ->set('from', '2026-05-14')
            ->set('to', '2026-05-14')
            ->call('run')
            ->assertDontSee('No candles for this instrument')
            ->assertSee('Trade Count');
    }

    public function test_run_shows_the_six_headline_metrics(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses(self::CLOSES);

        Livewire::test(BacktestWorkspace::class, ['strategy' => $this->strategy()])
            ->assertSee('Run Backtest')
            ->call('run')
            ->assertSee('Win Rate')
            ->assertSee('Profit Factor')
            ->assertSee('Expectancy')
            ->assertSee('Max Drawdown')
            ->assertSee('Net Return')
            ->assertSee('Trade Count')
            ->assertSee('Capital curve')
            ->assertSee('Trades');
    }

    public function test_claim_vs_actual_banner(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses(self::CLOSES);

        Livewire::test(BacktestWorkspace::class, ['strategy' => $this->strategy(['claim' => ['min' => 80, 'max' => 90, 'metric' => 'win_rate']])])
            ->call('run')
            ->assertSee('Claim')
            ->assertSee('Actual')
            ->assertSee('Verdict')
            ->assertSeeInOrder(['win rate', 'Verdict']);
    }

    public function test_no_candles_shows_an_error(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(BacktestWorkspace::class, ['strategy' => $this->strategy()])
            ->call('run')
            ->assertSee('No candles for this instrument and window');
    }

    public function test_clicking_a_trade_opens_the_inspector_modal(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses(self::CLOSES);

        Livewire::test(BacktestWorkspace::class, ['strategy' => $this->strategy()])
            ->call('run')
            ->call('inspect', 0)
            ->assertSet('inspectOpen', true)
            ->assertSee('Strategy state at entry')
            ->assertSee('Trade assessment')
            ->assertSee('Capture efficiency')
            ->assertSee('Post-exit analysis')
            ->assertSee('Entry conditions')
            ->assertSee('Adjust Strategy Rules');
    }

    public function test_prev_next_move_the_cursor_without_leaving_inspection(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses(self::CLOSES);

        Livewire::test(BacktestWorkspace::class, ['strategy' => $this->strategy()])
            ->call('run')
            ->call('inspect', 0)
            ->call('nextTrade')
            ->assertSet('cursor', 1)
            ->assertSet('inspectOpen', true)
            ->call('prevTrade')
            ->call('prevTrade')
            ->assertSet('cursor', 0);   // clamped at zero
    }

    public function test_filters_narrow_the_trade_list(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses(self::CLOSES);

        Livewire::test(BacktestWorkspace::class, ['strategy' => $this->strategy()])
            ->call('run')
            ->assertSee('Winners')
            ->call('setFilter', 'losers')
            ->assertSet('filter', 'losers')
            ->assertSet('cursor', 0);
    }

    public function test_a_run_is_saved_and_shown_on_revisit_without_re_running(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses(self::CLOSES);
        $strategy = $this->strategy();

        Livewire::test(BacktestWorkspace::class, ['strategy' => $strategy])
            ->call('run')
            ->assertSee('Win Rate');

        $this->assertDatabaseHas('strategy_backtests', ['strategy_definition_id' => $strategy->id]);

        // A fresh mount (revisiting the tab) shows the saved run — hasRun is true without calling run().
        Livewire::test(BacktestWorkspace::class, ['strategy' => $strategy])
            ->assertSet('hasRun', true)
            ->assertSee('Saved backtest')
            ->assertSee('Win Rate')
            ->assertSee('Re-run Backtest');
    }

    public function test_changing_a_criterion_flags_the_saved_run_as_stale(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses(self::CLOSES);
        $strategy = $this->strategy();

        Livewire::test(BacktestWorkspace::class, ['strategy' => $strategy])
            ->call('run')
            ->assertDontSee('Criteria changed')
            ->set('capital', 250000)
            ->assertSee('Criteria changed');  // a different config than the saved run
    }

    public function test_adjust_rules_clones_the_strategy_and_jumps_to_the_wizard(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCloses(self::CLOSES);

        Livewire::test(BacktestWorkspace::class, ['strategy' => $this->strategy()])
            ->call('run')
            ->call('inspect', 0)
            ->call('adjustRules')
            ->assertRedirect();

        $draft = \App\Domain\Validation\Models\StrategyDraft::firstOrFail();
        $this->assertSame(5, $draft->current_step);                       // lands on the rules step
        $this->assertNotEmpty($draft->rules['entry']['conditions']);      // rules came across
    }
}
