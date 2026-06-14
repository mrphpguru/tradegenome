<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\Validation\Models\StrategyDefinition;
use App\Livewire\Lab\StrategyWizard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WizardDiagnosticTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_ui_flow_reaches_lockable_and_locks(): void
    {
        $this->actingAs(User::factory()->create());
        $t = Livewire::test(StrategyWizard::class);

        $t->set('intent', 'own_idea')->call('next');
        $t->set('name', 'EMA Triple Trend')->call('next');
        $t->set('instrument', 'NIFTY')->set('timeframe', 'm1')->set('direction', 'bull')->call('next');
        $t->set('edgeThesis', 'trend_persistence')->set('frequency', 'intraday')->set('holding', 'hours')->set('regimeWorks', ['trending_up'])->call('next');
        $t->set('failMaxDd', 15)->set('capitalMode', 'fixed')->set('capitalAmount', 100000)->set('confidence', 7)->call('next');

        $t->call('addIndicator');
        $t->set('rules.indicators.0.period', 5);
        $t->call('addEntryCondition');
        $t->set('rules.entry.conditions.0.left', 'close')->set('rules.entry.conditions.0.op', 'gt')->set('rules.entry.conditions.0.right', 'ema5');
        $t->call('next');

        $t->set('predictedFailure', 'trend_disappeared')->call('next');

        $t->assertSet('step', 7)->assertViewHas('canLock', true);
        $t->call('lock')->assertRedirect();
        $this->assertSame(1, StrategyDefinition::count());
    }

    public function test_locking_an_incomplete_study_shows_what_is_missing_not_silence(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(StrategyWizard::class)
            ->set('name', 'Half idea')
            ->call('lock')                       // user hits the button too early
            ->assertSet('attemptedLock', true)
            ->assertSet('step', 8)
            ->assertSee('finish these')          // feedback, not a dead button
            ->assertSee('Add at least one entry condition.');

        $this->assertSame(0, StrategyDefinition::count());
    }

    public function test_clicking_a_blocker_jumps_to_its_step_and_highlights_the_field(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(StrategyWizard::class)
            ->call('focusBlocker', 7, 'predicted')   // as a clicked blocker would
            ->assertSet('step', 7)
            ->assertSet('highlight', 'predicted')
            ->assertSee('ring-amber-400');           // the highlight ring is rendered on that field
    }
}
