<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\Validation\Models\StrategyDefinition;
use App\Livewire\Lab\StrategyDetail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

class StrategyDetailTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;

    private function emaStrategy(): StrategyDefinition
    {
        return StrategyDefinition::create([
            'name' => 'EMA Triple Trend',
            'instrument_scope' => ['NIFTY'],
            'timeframe' => 'm1',
            'created_by' => null,
            'ruleset' => [
                'indicators' => ['ema5' => ['fn' => 'ema', 'input' => 'close', 'period' => 5]],
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]],
                'exit' => ['any' => [['consecutive' => ['bars' => 2, 'condition' => ['op' => 'lt', 'left' => 'close', 'right' => 'ema5']]]]],
            ],
            'metadata_json' => ['thesis' => [
                'summary' => 'Ride sustained up-trends above the EMAs.',
                'best' => 'Strong trends',
                'worst' => 'Choppy ranges',
            ]],
        ]);
    }

    private function seedCandles(): void
    {
        foreach ([0, 1, 2] as $i) {
            $this->canonicalBarFromLegacyRow([
                'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
                'granularity' => 'm1', 'contract_expiry' => '',
                'ts' => CarbonImmutable::parse('2026-05-14 09:15:00')->addMinutes($i),
                'open' => 100, 'high' => 101, 'low' => 99, 'close' => 100, 'volume' => 1000,
            ]);
        }
    }

    public function test_definition_tab_renders_human_readable_rules(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(StrategyDetail::class, ['strategy' => $this->emaStrategy()])
            ->assertOk()
            ->assertSee('EMA Triple Trend')
            ->assertSee('Long (buys)')
            ->assertSee('ema5 = EMA(close, 5)')          // human-readable rules kept
            ->assertSee('close > ema5')
            ->assertSee('2 consecutive bars where close < ema5')
            ->assertSee('Validation lifecycle')          // new trader-perspective sections
            ->assertSee('Next action')
            ->assertSee('Strategy thesis')
            ->assertSee('Claim / Hypothesis')
            ->assertSee('Ride sustained up-trends')      // thesis summary
            ->assertSee('Strong trends')                 // best environment
            ->assertSee('Choppy ranges');                // worst environment
    }

    public function test_data_gap_drives_next_action_and_lifecycle(): void
    {
        $this->actingAs(User::factory()->create());
        // no candles seeded → runnable rules but no data

        Livewire::test(StrategyDetail::class, ['strategy' => $this->emaStrategy()])
            ->assertSee('Fix the data gap')                   // next action
            ->assertSee('Awaiting data — candles not ingested') // validation status
            ->assertSee('dataset:ingest-candles');            // actionable hint
    }

    public function test_runnable_recommends_backtest(): void
    {
        $this->actingAs(User::factory()->create());
        $this->seedCandles();

        Livewire::test(StrategyDetail::class, ['strategy' => $this->emaStrategy()])
            ->assertSee('Run a backtest')
            ->assertSee('Data ready — not yet backtested');
    }

    public function test_tabs_switch_to_placeholders(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(StrategyDetail::class, ['strategy' => $this->emaStrategy()])
            ->assertSet('tab', 'definition')
            ->call('setTab', 'backtest')
            ->assertSet('tab', 'backtest')
            ->assertSee('Run Backtest')       // backtest tab hosts the live workspace
            ->call('setTab', 'compare')
            ->assertSet('tab', 'compare')
            ->assertSee('coming soon')         // compare remains a placeholder
            ->call('setTab', 'bogus')
            ->assertSet('tab', 'definition'); // invalid tab falls back
    }

    public function test_structured_claim_does_not_break_rendering(): void
    {
        $this->actingAs(User::factory()->create());
        $strategy = $this->emaStrategy();
        // metadata_json.claim stored as a structured array (study registry template shape)
        // the exact shape that crashed in dev: a structured win-rate claim
        $strategy->update(['metadata_json' => ['claim' => ['min' => 80, 'max' => 90, 'metric' => 'win_rate']]]);

        Livewire::test(StrategyDetail::class, ['strategy' => $strategy])
            ->assertOk()
            ->assertSee('win rate 80–90');
    }

    public function test_full_page_route_renders(): void
    {
        $this->actingAs(User::factory()->create());
        $strategy = $this->emaStrategy();

        $this->get(route('lab.strategy', $strategy))
            ->assertOk()
            ->assertSee('EMA Triple Trend')
            ->assertSee('close > ema5');
    }

    public function test_definition_tab_renders_a_process_strategy_as_a_sequence(): void
    {
        $this->actingAs(User::factory()->create());

        $strategy = StrategyDefinition::create([
            'name' => 'Rejection Short', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm5', 'created_by' => null,
            'ruleset' => [],
            'process_json' => [
                'direction' => 'bear', 'instrument' => 'NIFTY', 'timeframe' => 'm5',
                'indicators' => [['name' => 'ema5', 'fn' => 'ema', 'input' => 'close', 'period' => 5]],
                'steps' => [
                    ['kind' => 'wait_for', 'condition' => ['all' => [['left' => 'low', 'op' => 'gt', 'right' => 'ema5']]], 'risk' => null, 'anchor' => null],
                    ['kind' => 'mark', 'condition' => ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 'open']]], 'risk' => null, 'anchor' => 'rej'],
                    ['kind' => 'enter_when', 'condition' => ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 'rej.low']]], 'risk' => null, 'anchor' => null],
                    ['kind' => 'exit', 'condition' => null, 'risk' => ['stop' => ['anchor' => 'previous', 'field' => 'high'], 'target' => ['r_multiple' => 6]], 'anchor' => null],
                ],
            ],
        ]);

        Livewire::test(StrategyDetail::class, ['strategy' => $strategy])
            ->assertOk()
            ->assertSee('Short')                       // direction read from the Process, not the empty ruleset
            ->assertSee('The sequence')
            ->assertSee('Mark «rej»')
            ->assertSee('close < rej.low')             // anchor reference rendered
            ->assertSee('Stop = previous.high')
            ->assertSee('Target = 1 : 6')
            ->assertDontSee('No entry conditions defined.')
            // plain-English gloss under each step
            ->assertSee("the low stays above ema5 (price isn't touching it)")
            ->assertSee('Mark the candle where the candle is red')
            ->assertSee('Enter short the moment')
            ->assertSee('the stop just beyond the previous candle')
            ->assertSee('1:6 reward');
    }

    public function test_another_users_strategy_is_forbidden(): void
    {
        $owner = User::factory()->create();
        $strategy = $this->emaStrategy();
        $strategy->update(['created_by' => $owner->id]);

        $this->actingAs(User::factory()->create()); // a different user

        Livewire::test(StrategyDetail::class, ['strategy' => $strategy])
            ->assertForbidden();
    }
}
