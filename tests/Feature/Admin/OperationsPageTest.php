<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The super-admin Operations reference — lists every project command (purpose · risk · harm) + the
 * live schedule.
 */
class OperationsPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_sees_the_command_reference(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        $resp = $this->actingAs($admin)->get('/admin/operations');

        $resp->assertOk();
        $resp->assertSee('Operations');
        $resp->assertSee('option-structure:backfill');   // a project command
        $resp->assertSee('kotak:connect');
        $resp->assertSee('Broker session');               // a risk label
        $resp->assertSee('Scheduler');                    // the schedule section
    }

    public function test_non_super_admin_is_forbidden(): void
    {
        $user = User::factory()->create(['is_super_admin' => false]);

        $this->actingAs($user)->get('/admin/operations')->assertForbidden();
    }
}
