<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\Validation\Models\StrategyDraft;
use App\Livewire\Lab\StrategyWizard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WizardPositionPlanTest extends TestCase
{
    use RefreshDatabase;

    public function test_entry_size_with_a_partial_persists_the_generic_shape(): void
    {
        $this->actingAs(User::factory()->create());

        $t = Livewire::test(StrategyWizard::class)
            ->set('posEntryQty', 3)
            ->set('posEntryUnit', 'lots')
            ->set('posPartialOn', true)
            ->set('posPartialQty', 2)
            ->set('posPartialPoints', 20);

        $plan = StrategyDraft::find($t->get('draftId'))->position_plan;

        $this->assertSame(3, $plan['entry']['quantity']);
        $this->assertSame('lots', $plan['entry']['unit']);
        // first tranche = the +20 partial booking 2 lots; second = the remainder runner on signal
        $this->assertSame('target', $plan['exits'][0]['trigger']['type']);
        $this->assertEquals(20, $plan['exits'][0]['trigger']['value']);   // JSON round-trips 20.0 → 20
        $this->assertSame(2, $plan['exits'][0]['allocation']['value']);
        $this->assertSame('remainder', $plan['exits'][1]['allocation']['mode']);
        $this->assertSame('signal', $plan['exits'][1]['trigger']['type']);
    }

    public function test_a_partial_that_does_not_leave_a_runner_is_dropped(): void
    {
        $this->actingAs(User::factory()->create());

        $t = Livewire::test(StrategyWizard::class)
            ->set('posEntryQty', 3)
            ->set('posPartialOn', true)
            ->set('posPartialQty', 3)   // booking the whole position — no runner
            ->set('posPartialPoints', 20);

        $exits = StrategyDraft::find($t->get('draftId'))->position_plan['exits'];

        // only the remainder runner survives
        $this->assertCount(1, $exits);
        $this->assertSame('signal', $exits[0]['trigger']['type']);
    }

    public function test_no_entry_size_stores_no_plan(): void
    {
        $this->actingAs(User::factory()->create());

        $t = Livewire::test(StrategyWizard::class)->set('name', 'No size study');

        $this->assertNull(StrategyDraft::find($t->get('draftId'))->position_plan);
    }
}
