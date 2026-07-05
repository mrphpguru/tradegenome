<?php

namespace Tests\Feature\Coach;

use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Livewire\Coach\StrategyCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Strategy Check — "is my strategy valid right now?" evaluates the trader's own entry rules against the
 * latest facts (evidence, never a market call).
 */
class StrategyCheckTest extends TestCase
{
    use RefreshDatabase;

    private function makeStrategy(int $userId): StrategyDefinition
    {
        return StrategyDefinition::create([
            'created_by' => $userId,
            'name' => 'My BOS Momentum',
            'instrument_scope' => ['NIFTY'],
            'timeframe' => 'm5',
            'style' => Style::Positional,
            'status' => StrategyStatus::Validated,
            'metadata_json' => ['structure' => [
                'name' => 'My BOS Momentum', 'direction' => 'bullish', 'logic' => 'all',
                'entry' => [
                    ['type' => 'bos', 'dir' => 'bullish', 'lookback' => 4, 'enabled' => true],
                    ['type' => 'fvg_live', 'dir' => 'bullish', 'lookback' => 4, 'enabled' => true],
                ],
                'risk' => ['stop_pct' => 0.4, 'target_r' => 2.0, 'cooldown' => 0],
            ]],
        ]);
    }

    public function test_super_admin_can_check_their_strategy(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $this->makeStrategy($admin->id);

        Livewire::actingAs($admin)->test(StrategyCheck::class)
            ->assertOk()
            ->assertSee('Strategy Check')
            ->assertSee('My BOS Momentum')
            ->assertSee('NIFTY')
            ->assertSee('Break of Structure')          // a condition label
            ->assertSee('not a recommendation');        // doctrine: evidence, not a call
    }

    public function test_conditions_with_no_price_data_are_shown_as_pending_not_failed(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $this->makeStrategy($admin->id);

        // No candles/facts seeded → price conditions are "can't check yet", not "not met".
        Livewire::actingAs($admin)->test(StrategyCheck::class)
            ->assertSee('data pending');
    }

    public function test_non_super_admin_is_forbidden(): void
    {
        $user = User::factory()->create(['is_super_admin' => false]);

        $this->actingAs($user)->get('/admin/coach')->assertForbidden();
    }
}
