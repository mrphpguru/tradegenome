<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Livewire\Lab\StrategyBuilder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StrategyBuilderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    private User $user;

    public function test_builds_and_saves_a_sequential_strategy_as_a_process(): void
    {
        Livewire::test(StrategyBuilder::class)          // mounts pre-loaded with the rejection-short example
            ->set('name', 'My Rejection Short')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect();

        $strategy = StrategyDefinition::where('name', 'My Rejection Short')->first();
        $this->assertNotNull($strategy);
        $this->assertSame($this->user->id, $strategy->created_by);
        $this->assertNotNull($strategy->process_json);

        // The stored process round-trips and is a real multi-step (sequential) strategy.
        $process = StrategyProcess::fromArray($strategy->process_json);
        $this->assertTrue($process->hasSequentialSteps());
        $this->assertSame('bear', $process->direction->value);
        // wait_for + mark + enter_when + the appended Exit step.
        $this->assertCount(4, $process->steps);
        // The invalidation (reset if price touches EMA5) is authored and persisted.
        $this->assertNotNull($process->reset);
        $this->assertSame('low', $process->reset['any'][0]['left']);

        // The «rejection» Glossary term is defined and the Mark step references it.
        $this->assertArrayHasKey('rejection', $process->glossary);
        $this->assertSame('upper_wick_pct', $process->glossary['rejection']['all'][0]['left']);
        $markCondition = $process->steps[1]->condition['all'][0];
        $this->assertSame('rejection', $markCondition['term']);

        // A locked thesis is pre-registered, so the strategy gets a verdict.
        $this->assertNotNull($strategy->thesis);
        $this->assertTrue($strategy->thesis->isLocked());
        $this->assertSame(7, $strategy->thesis->confidence);
        $this->assertSame('mean_reversion', $strategy->thesis->edge_thesis->value);
    }

    public function test_shows_live_plain_english_notes_while_building(): void
    {
        Livewire::test(StrategyBuilder::class)          // pre-loaded with the rejection-short example
            ->assertSee("the low stays above ema5 (price isn't touching it)")
            ->assertSee('Mark the candle where it\'s a «rejection» candle')
            ->assertSee('Enter short the moment')
            ->assertSee('the stop just beyond the previous candle');
    }

    public function test_operand_pickers_offer_price_candle_shape_indicators_and_marked_candles(): void
    {
        // The rejection example defines ema5 and Marks «rej», so the pickers must offer both —
        // and the candle-geometry primitives the Glossary is built on.
        $builder = new StrategyBuilder;
        $builder->loadRejectionExample();
        $groups = $builder->operandGroups();

        $this->assertSame(['open', 'high', 'low', 'close', 'volume'], $groups['Price']);
        $this->assertContains('upper_wick_pct', $groups['Candle shape']);
        $this->assertContains('ema5', $groups['Indicators']);
        $this->assertContains('rej.low', $groups['Marked candles']);
        $this->assertContains('previous.high', $groups['Marked candles']);
    }

    public function test_left_operand_renders_as_a_picker_not_free_text(): void
    {
        Livewire::test(StrategyBuilder::class)
            ->assertSeeHtml('<optgroup label="Candle shape">')
            ->assertSeeHtml('id="tg-operands"');
    }

    public function test_requires_exactly_one_enter_step(): void
    {
        Livewire::test(StrategyBuilder::class)
            ->set('name', 'No Entry')
            ->set('steps', [
                ['kind' => 'wait_for', 'anchor' => '', 'conditions' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]],
            ])
            ->call('save')
            ->assertSet('error', fn ($e) => is_string($e) && str_contains($e, 'exactly one'));

        $this->assertSame(0, StrategyDefinition::where('name', 'No Entry')->count());
    }

    public function test_crossover_template_saves_a_systematic_process(): void
    {
        Livewire::test(StrategyBuilder::class)
            ->call('loadCrossoverExample')
            ->set('name', 'My Crossover')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect();

        $process = StrategyProcess::fromArray(StrategyDefinition::where('name', 'My Crossover')->first()->process_json);
        $this->assertFalse($process->hasSequentialSteps()); // a single enter trigger
        $this->assertSame('bull', $process->direction->value);
    }
}
