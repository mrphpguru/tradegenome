<?php

namespace Tests\Feature\Livewire\Today;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Preparation\Enums\MarketBias;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Livewire\Today\TodayCockpit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TodayCockpitTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private string $tz = 'Asia/Kolkata';

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['timezone' => $this->tz]);
        $this->actingAs($this->user);
    }

    public function test_it_renders_and_defaults_to_today(): void
    {
        Livewire::test(TodayCockpit::class)
            ->assertOk()
            ->assertSet('tradingDate', CarbonImmutable::now($this->tz)->format('Y-m-d'))
            ->assertSee('Morning')
            ->assertSee('Evening');
    }

    public function test_saving_preparation_persists_and_rehydrates(): void
    {
        Livewire::test(TodayCockpit::class)
            ->set('marketBias', MarketBias::Bullish->value)
            ->set('biasConfidence', 80)
            ->set('watchlist', 'nifty, banknifty , nifty')
            ->call('savePreparation')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('daily_preparations', [
            'user_id' => $this->user->id,
            'market_bias' => 'bullish',
            'bias_confidence' => 80,
        ]);

        // Watchlist is normalized (upper-cased + de-duped).
        $prep = \App\Domain\Preparation\Models\DailyPreparation::first();
        $this->assertSame(['NIFTY', 'BANKNIFTY'], $prep->watchlist);
    }

    public function test_confidence_rejects_off_scale_values(): void
    {
        Livewire::test(TodayCockpit::class)
            ->set('biasConfidence', 55)
            ->call('savePreparation')
            ->assertHasErrors('biasConfidence');
    }

    public function test_add_plan_then_scenario_then_remove(): void
    {
        $component = Livewire::test(TodayCockpit::class)
            ->set('planSymbol', 'BANKNIFTY')
            ->set('planMarket', Market::NSE->value)
            ->call('addPlan')
            ->assertHasNoErrors();

        $plan = \App\Domain\Preparation\Models\TradePlan::where('user_id', $this->user->id)->firstOrFail();
        $this->assertSame('BANKNIFTY', $plan->symbol);

        $component
            ->set("scenarioType.{$plan->id}", 'bullish')
            ->set("scenarioEntry.{$plan->id}", '100')
            ->set("scenarioStop.{$plan->id}", '95')
            ->set("scenarioTarget.{$plan->id}", '110')
            ->call('addScenario', $plan->id)
            ->assertHasNoErrors();

        $this->assertDatabaseHas('trade_plan_scenarios', [
            'trade_plan_id' => $plan->id, 'type' => 'bullish',
        ]);

        $scenario = $plan->scenarios()->firstOrFail();
        $component->call('removeScenario', $scenario->id);
        $this->assertDatabaseMissing('trade_plan_scenarios', ['id' => $scenario->id]);

        $component->call('removePlan', $plan->id);
        $this->assertDatabaseMissing('trade_plans', ['id' => $plan->id]);
    }

    public function test_add_plan_requires_a_symbol(): void
    {
        Livewire::test(TodayCockpit::class)
            ->set('planSymbol', '')
            ->call('addPlan')
            ->assertHasErrors('planSymbol');
    }

    public function test_evening_section_shows_todays_closed_pnl(): void
    {
        $version = $this->makeStrategyVersion();
        $closed = CarbonImmutable::now($this->tz)->setTime(10, 30)->utc();

        StrategyExecution::create([
            'user_id' => $this->user->id,
            'strategy_version_id' => $version->id,
            'symbol' => 'NIFTY',
            'market' => Market::NSE->value,
            'direction' => Direction::Long->value,
            'status' => ExecutionStatus::Closed->value,
            'realized_pnl' => '150',
            'realized_r' => '1.0',
            'planned_at' => $closed->subHour(),
            'opened_at' => $closed->subHour(),
            'closed_at' => $closed,
        ]);

        Livewire::test(TodayCockpit::class)
            ->assertSee('NIFTY')
            ->assertSee('150.00');
    }

    public function test_live_section_renders_the_pre_trade_checklist_for_open_trades(): void
    {
        $version = $this->makeStrategyVersion();
        StrategyExecution::create([
            'user_id' => $this->user->id,
            'strategy_version_id' => $version->id,
            'symbol' => 'BANKNIFTY',
            'market' => Market::NSE->value,
            'direction' => Direction::Long->value,
            'status' => ExecutionStatus::Open->value,
            'planned_at' => now(),
            'opened_at' => now(),
        ]);

        Livewire::test(TodayCockpit::class)
            ->assertOk()
            ->assertSee('Pre-trade checklist')
            ->assertSee('Bias confirmed');
    }

    public function test_scorecard_renders_with_a_process_score(): void
    {
        Livewire::test(TodayCockpit::class)
            ->assertOk()
            ->assertSee('Process scorecard')
            ->assertSee('Preparation')
            ->assertSee('Plan adherence')
            ->assertSee('Reflection');
    }

    public function test_cockpit_copy_uses_only_descriptive_vocabulary(): void
    {
        // Dress the day so prep + plan + scorecard copy paths all fire.
        $version = $this->makeStrategyVersion();
        $closed = CarbonImmutable::now($this->tz)->setTime(10, 0)->utc();
        StrategyExecution::create([
            'user_id' => $this->user->id,
            'strategy_version_id' => $version->id,
            'symbol' => 'NIFTY',
            'market' => Market::NSE->value,
            'direction' => Direction::Long->value,
            'status' => ExecutionStatus::Closed->value,
            'realized_pnl' => '120',
            'realized_r' => '1.00',
            'planned_stop' => '95',
            'planned_at' => $closed->subHour(),
            'opened_at' => $closed->subHour(),
            'closed_at' => $closed,
        ]);

        $component = Livewire::test(TodayCockpit::class)
            ->set('marketBias', 'bullish')
            ->set('planSymbol', 'BANKNIFTY')
            ->call('addPlan');

        $forbidden = [
            'causes', 'caused', 'because', 'leads to', 'results in',
            'proves', 'shows that', 'significant', 'significantly',
            'should', 'avoid', 'always', 'never',
            'aggressive', 'reckless', 'disciplined', 'undisciplined',
            'better', 'worse', 'improvement', 'declined',
            'streak', 'chase', 'revenge', 'addict', 'overtraded',
        ];
        foreach ($forbidden as $word) {
            $component->assertDontSee($word, escape: false);
        }
    }

    public function test_only_my_plans_can_be_removed(): void
    {
        $other = User::factory()->create();
        $prep = app(\App\Domain\Preparation\Services\PreparationService::class)
            ->findOrStartForDate($other->id, CarbonImmutable::now($this->tz)->format('Y-m-d'));
        $plan = app(\App\Domain\Preparation\Services\PreparationService::class)
            ->addPlan(new \App\Domain\Preparation\DTOs\TradePlanData(
                dailyPreparationId: $prep->id, userId: $other->id, symbol: 'SECRET',
            ));

        Livewire::test(TodayCockpit::class)->call('removePlan', $plan->id);

        // Still there — the acting user cannot delete another user's plan.
        $this->assertDatabaseHas('trade_plans', ['id' => $plan->id]);
    }

    private function makeStrategyVersion(): StrategyVersion
    {
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'S']);

        return StrategyVersion::create([
            'strategy_id' => $strategy->id,
            'version_number' => 1,
            'is_active' => true,
            'effective_from' => now(),
        ]);
    }
}
