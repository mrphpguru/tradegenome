<?php

namespace Tests\Feature\PublicLab;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicSiteOnlyTest extends TestCase
{
    use LabFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->publishLab();
    }

    protected function tearDown(): void
    {
        $this->tearDownLab();
        parent::tearDown();
    }

    public function test_the_public_server_answers_the_lab_only(): void
    {
        config(['public_lab.site_only' => true]);

        $this->get('/')->assertRedirect('/lab');
        $this->get('/lab')->assertOk();
        $this->get('/lab/gold/asiafvg')->assertOk();
        $this->get('/lab/gold/asiafvg/pictures')->assertOk();
        $this->get('/login')->assertOk();
        $this->get('/admin/dashboard')->assertRedirect('/admin/system/lab-comments');
        $this->get('/admin/system/lab-comments')->assertRedirect('/login');
        foreach (['/admin/journal', '/admin/system/operations', '/internal/sentinel/strategies', '/register', '/admin/analytics'] as $path) {
            $this->get($path)->assertNotFound();
        }
        $this->postJson('/internal/sentinel/trades', [])->assertNotFound();
    }

    public function test_the_owner_reviews_lab_comments_on_the_public_server(): void
    {
        config(['public_lab.site_only' => true]);
        $owner = User::factory()->create(['is_super_admin' => true]);

        $this->actingAs($owner)->get('/admin/system/lab-comments')->assertOk();
        $this->actingAs($owner)->get('/admin/system/lab-weekly')->assertOk();
        $this->actingAs($owner)->get('/admin/system/lab-requests')->assertOk();
        $this->actingAs($owner)->get('/admin/journal')->assertNotFound();
    }

    public function test_privacy_terms_and_contact_pages_are_public_and_linked_from_every_footer(): void
    {
        config(['public_lab.site_only' => true, 'public_lab.contact_email' => 'lab@example.test']);

        $this->get('/lab/about/privacy')->assertOk()->assertSee('Privacy');
        $this->get('/lab/about/terms')->assertOk()->assertSee('Terms');
        $this->get('/lab/about/contact')->assertOk()->assertSee('lab@example.test');
        $this->get('/lab/about/cookies')->assertNotFound();
        $this->get('/lab')->assertOk()->assertSee('/lab/about/privacy', false)->assertSee('/lab/about/contact', false);
        $this->get('/lab/gold/asiafvg')->assertOk()->assertSee('/lab/about/terms', false);
    }

    public function test_off_by_default_so_the_t40_is_unchanged(): void
    {
        $this->get('/')->assertRedirect('/admin/dashboard');
    }
}
