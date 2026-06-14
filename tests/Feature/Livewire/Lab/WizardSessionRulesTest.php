<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\Validation\Models\StrategyDraft;
use App\Livewire\Lab\StrategyWizard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WizardSessionRulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_session_times_persist_for_an_intraday_strategy(): void
    {
        $this->actingAs(User::factory()->create());

        $t = Livewire::test(StrategyWizard::class)
            ->set('style', 'intraday')
            ->set('sessionEnterOn', true)
            ->set('rules.session.enterAfter', '09:30')
            ->set('sessionSquareOffOn', true)
            ->set('rules.session.squareOffAt', '15:15');

        $session = StrategyDraft::find($t->get('draftId'))->rules['session'];
        $this->assertSame('09:30', $session['enterAfter']);
        $this->assertSame('15:15', $session['squareOffAt']);
    }

    public function test_switching_to_swing_strips_session_from_the_persisted_draft(): void
    {
        $this->actingAs(User::factory()->create());

        $t = Livewire::test(StrategyWizard::class)
            ->set('style', 'intraday')
            ->set('sessionEnterOn', true)
            ->set('rules.session.enterAfter', '09:30')
            ->set('style', 'swing');

        $session = StrategyDraft::find($t->get('draftId'))->rules['session'];
        $this->assertNull($session['enterAfter']);
    }

    public function test_unchecking_a_toggle_clears_its_time(): void
    {
        $this->actingAs(User::factory()->create());

        $t = Livewire::test(StrategyWizard::class)
            ->set('sessionSquareOffOn', true)
            ->set('rules.session.squareOffAt', '15:15')
            ->set('sessionSquareOffOn', false);

        $this->assertNull($t->get('rules.session.squareOffAt'));
    }

    public function test_time_is_no_longer_an_operand_in_the_series_picker(): void
    {
        $this->actingAs(User::factory()->create());

        $series = Livewire::test(StrategyWizard::class)->viewData('series');

        $this->assertNotContains('time', $series);
    }
}
