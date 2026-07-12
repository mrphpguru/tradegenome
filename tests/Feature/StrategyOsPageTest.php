<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StrategyOsPageTest extends TestCase
{
    use RefreshDatabase;

    private function trader(): User
    {
        return User::factory()->create();
    }

    public function test_route_works_and_page_renders(): void
    {
        $this->actingAs($this->trader())
            ->get(route('strategy-os'))
            ->assertOk()
            ->assertSee('TradeGenome Strategy OS')
            ->assertSee('Turn your trading idea into a tested strategy.')
            ->assertSee('What trading idea are you thinking about today?')
            ->assertSee('Build Strategy')
            ->assertSee('Recent Conversations')
            ->assertSee('Strategy Progress')
            ->assertSee('How do you define a valid breakout?');
    }

    public function test_navigation_contains_strategy_os(): void
    {
        $this->actingAs($this->trader())
            ->get(route('strategy-os'))
            ->assertOk()
            ->assertSee('href="'.route('strategy-os').'"', false);
    }

    public function test_route_requires_authentication(): void
    {
        $this->get(route('strategy-os'))->assertRedirect();
    }
}
