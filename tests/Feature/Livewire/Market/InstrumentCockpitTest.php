<?php

namespace Tests\Feature\Livewire\Market;

use App\Livewire\Market\InstrumentCockpit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class InstrumentCockpitTest extends TestCase
{
    use RefreshDatabase;

    /** Surface-level forbidden vocabulary — the cockpit must stay descriptive (§0). */
    private const FORBIDDEN = [
        'because', 'should', 'aggressive', 'disciplined', 'favorable', 'reliable', 'guaranteed',
    ];

    public function test_renders_cold_start_for_a_user_with_no_history(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(InstrumentCockpit::class, ['instrument' => 'NIFTY'])
            ->assertOk()
            ->assertSee('Your status today')
            ->assertSee('Building your profile');
    }

    public function test_cockpit_copy_contains_no_forbidden_vocabulary(): void
    {
        $this->actingAs(User::factory()->create());

        $html = Livewire::test(InstrumentCockpit::class, ['instrument' => 'NIFTY'])->html();

        foreach (self::FORBIDDEN as $word) {
            $this->assertStringNotContainsStringIgnoringCase(
                $word,
                $html,
                "Cockpit copy must not contain the interpretive/judgmental word '{$word}'.",
            );
        }
    }

    public function test_route_renders_full_page_with_layout(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/admin/markets/NIFTY')
            ->assertOk()
            ->assertSee('Your status today');
    }

    public function test_view_toggle_switches_to_pro_placeholder(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(InstrumentCockpit::class, ['instrument' => 'NIFTY'])
            ->call('setView', 'pro')
            ->assertSet('view', 'pro')
            ->assertSee('Pro view is a later phase');
    }
}
