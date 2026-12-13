<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Mockup 113 (owner 13 Dec 2026): the logged-in shell shows only real things; the public server shows only lab links.
class AdminShellTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_shell_has_no_fake_parts_and_real_footer_links(): void
    {
        $owner = User::factory()->create(['is_super_admin' => true]);
        $page = $this->actingAs($owner)->get('/admin/system/lab-stats')->assertOk();

        $page->assertSee('Go to a page')->assertSee('Strategy library')->assertSee('Older pages')
            ->assertSee(route('publiclab.info', 'privacy'), false)->assertSee(route('market-data.feed'), false)
            ->assertDontSee('AI Insight')->assertDontSee('All systems normal')->assertDontSee('href="#"', false)
            ->assertDontSee('Search strategies, executions, symbols');
    }

    public function test_the_public_server_menu_shows_only_the_truth_lab(): void
    {
        config(['public_lab.site_only' => true]);
        $owner = User::factory()->create(['is_super_admin' => true]);
        $page = $this->actingAs($owner)->get('/admin/system/lab-stats')->assertOk();

        $page->assertSee('Visitor stats')->assertSee('Weekly post')
            ->assertDontSee('New execution')->assertDontSee('Strategy library')->assertDontSee('Feed status')
            ->assertDontSee(route('profile'), false);
    }
}
