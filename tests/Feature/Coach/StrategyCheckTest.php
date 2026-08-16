<?php

namespace Tests\Feature\Coach;

use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Livewire\Coach\StrategyCheck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

/**
 * Strategy Check — "is my strategy valid right now?" evaluates the trader's own entry rules against the
 * latest facts (evidence, never a market call).
 */
class StrategyCheckTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalInstrument;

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

    public function test_met_condition_shows_evidence_and_a_live_freshness_banner(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);

        $strategy = StrategyDefinition::create([
            'created_by' => $admin->id,
            'name' => 'Bullish BOS',
            'instrument_scope' => ['NIFTY'],
            'timeframe' => 'm5',
            'style' => Style::Positional,
            'status' => StrategyStatus::Validated,
            'metadata_json' => ['structure' => [
                'name' => 'Bullish BOS', 'direction' => 'bullish', 'logic' => 'all',
                'entry' => [['type' => 'bos', 'dir' => 'bullish', 'lookback' => 4, 'enabled' => true]],
                'risk' => ['stop_pct' => 0.4, 'target_r' => 2.0],
            ]],
        ]);

        // Five recent 5-minute bars → last bar index 4, timestamped now (freshness = live).
        // Seeded as the 25 CANONICAL minutes they derive from: instrument_bars stores m1 only, and
        // m5 is a projection of it, so the fixture supplies the grain the store actually holds.
        $instrumentId = $this->seedCanonicalInstrument('NIFTY')->id;
        for ($k = 0; $k < 25; $k++) {
            DB::table('instrument_bars')->insert([
                'instrument_id' => $instrumentId, 'granularity' => 'm1',
                'ts_utc' => Carbon::now()->subMinutes(24 - $k)->format('Y-m-d H:i:s'),
                'open' => 100, 'high' => 101, 'low' => 99, 'close' => 100,
                'volume' => 0, 'provider' => 'test', 'grade' => 0, 'revision' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // A confirmed bullish BOS at the last bar → the condition is met, with evidence.
        StructureFact::create([
            'fact_id' => 'test-bos-1', 'fact_type' => 'structure.bos', 'symbol' => 'NIFTY', 'timeframe' => 'm5',
            'formed_at_index' => 4, 'confirmed_at_index' => 4, 'direction' => 'bullish',
            'price_ref' => ['values' => []], 'attributes' => [], 'layer' => 2, 'detector' => 'test',
            'detector_version' => '1', 'params_version' => '1', 'schema_version' => '1',
        ]);

        Livewire::actingAs($admin)->test(StrategyCheck::class, ['strategyId' => $strategy->id])
            ->assertSee('Entry conditions met')       // the verdict, not a bare checkmark
            ->assertSee('bullish BOS confirmed')       // the observed evidence line
            ->assertSee('Data live');                  // freshness banner is prominent
    }

    public function test_non_super_admin_is_forbidden(): void
    {
        $user = User::factory()->create(['is_super_admin' => false]);

        $this->actingAs($user)->get('/admin/coach')->assertForbidden();
    }
}
