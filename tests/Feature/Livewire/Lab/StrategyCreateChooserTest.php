<?php

namespace Tests\Feature\Livewire\Lab;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StrategyCreateChooserTest extends TestCase
{
    use RefreshDatabase;

    public function test_chooser_offers_both_the_quick_build_and_the_guided_setup(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('lab.create'))
            ->assertOk()
            ->assertSee('Quick build')
            ->assertSee('Guided setup')
            ->assertSee('Shorter')
            ->assertSee('Longer')
            ->assertSee(route('lab.build'))    // Quick build → the sequence canvas
            ->assertSee(route('lab.wizard'));  // Guided setup → the 9-step wizard
    }

    public function test_lab_home_routes_new_strategy_through_the_chooser(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(route('lab.home'))
            ->assertOk()
            ->assertSee(route('lab.create'));
    }
}
