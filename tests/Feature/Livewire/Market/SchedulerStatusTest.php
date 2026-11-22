<?php

namespace Tests\Feature\Livewire\Market;

use App\Livewire\Market\SchedulerStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The scheduler-page doctrine: the page enumerates the REAL schedule (routes/console.php), so every
 * registered job appears — including config-gated ones, shown as "disabled" rather than missing.
 */
class SchedulerStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_every_scheduled_job_from_routes_console(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(SchedulerStatus::class)
            ->assertOk()
            // A representative spread across cadences + gates must all be present.
            ->assertSee('market:capture-chains')
            ->assertSee('futures:sync-bars')
            ->assertSee('capture:watchdog')
            ->assertSee('instruments:sync-kotak')
            ->assertSee('capture:completeness')
            ->assertSee('market:provider-health')   // sync-gated
            ->assertSee('broker:sync-executions')   // auto_sync-gated
            ->assertSee('market:backfill-bhavcopy');
    }

    public function test_total_reflects_the_whole_schedule_not_a_hardcoded_subset(): void
    {
        $this->actingAs(User::factory()->create());

        $data = Livewire::test(SchedulerStatus::class)->viewData('total');

        // routes/console.php registers ~18 jobs; assert we're well past the old hardcoded 4.
        $this->assertGreaterThanOrEqual(15, $data);
    }

    public function test_a_gated_job_reads_disabled_not_missing(): void
    {
        // In the test env sync.enabled defaults false, so market:provider-health must render as Disabled.
        config(['marketdata.sync.enabled' => false]);
        $this->actingAs(User::factory()->create());

        $jobs = collect(Livewire::test(SchedulerStatus::class)->viewData('jobs'));
        $health = $jobs->firstWhere('command', 'market:provider-health');

        $this->assertNotNull($health, 'provider-health must be listed even when disabled');
        $this->assertSame('disabled', $health['status']);
    }
}
