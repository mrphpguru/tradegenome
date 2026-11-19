<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_front_door_leads_to_sign_in_for_a_guest(): void
    {
        $this->get('/')->assertRedirect('/admin/dashboard');
        $this->get('/admin/dashboard')->assertRedirect('/login');
    }

    public function test_the_sign_in_page_has_a_way_back_to_sentinel(): void
    {
        $sentinel = config('app_map.services.sentinel');
        $this->assertNotEmpty($sentinel);

        $this->get('/login')
            ->assertOk()
            ->assertSee('id="tg-sentinel"', false)
            ->assertSee('href="'.$sentinel['path'].'"', false)
            ->assertSee('Back to Sentinel')
            ->assertSee('id="tg-theme"', false);
    }
}
