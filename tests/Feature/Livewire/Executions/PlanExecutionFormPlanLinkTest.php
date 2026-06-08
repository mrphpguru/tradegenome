<?php

namespace Tests\Feature\Livewire\Executions;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Preparation\DTOs\ScenarioData;
use App\Domain\Preparation\DTOs\TradePlanData;
use App\Domain\Preparation\Enums\MarketBias;
use App\Domain\Preparation\Enums\ScenarioType;
use App\Domain\Preparation\Models\TradePlan;
use App\Domain\Preparation\Services\PreparationService;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Livewire\Executions\PlanExecutionForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PlanExecutionFormPlanLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        $this->version = $this->makeStrategyVersion($this->user);
        $this->actingAs($this->user);
    }

    public function test_mounting_with_a_plan_prefills_the_form(): void
    {
        $plan = $this->planWithScenario();

        Livewire::test(PlanExecutionForm::class, ['trade_plan_id' => $plan->id])
            ->assertSet('symbol', 'BANKNIFTY')
            ->assertSet('market', Market::NSE->value)
            ->assertSet('strategy_version_id', $this->version->id)
            ->assertSet('planned_entry', '100')
            ->assertSet('planned_stop', '95')
            ->assertSet('planned_target', '110');
    }

    public function test_planning_links_the_execution_to_the_plan(): void
    {
        $plan = $this->planWithScenario();

        Livewire::test(PlanExecutionForm::class, ['trade_plan_id' => $plan->id])
            ->set('planned_quantity', '50')
            ->call('plan')
            ->assertHasNoErrors();

        $execution = StrategyExecution::where('user_id', $this->user->id)->firstOrFail();
        $this->assertSame($plan->id, $execution->trade_plan_id);
        // Reverse relation resolves the same execution.
        $this->assertSame($execution->id, $plan->executions()->first()?->id);
    }

    public function test_a_foreign_plan_id_is_never_linked(): void
    {
        $other = User::factory()->create();
        $otherPrep = app(PreparationService::class)->findOrStartForDate($other->id, '2026-06-06');
        $foreignPlan = app(PreparationService::class)->addPlan(new TradePlanData(
            dailyPreparationId: $otherPrep->id, userId: $other->id, symbol: 'SECRET',
        ));

        // Mounting with a foreign id clears the link and does not leak the symbol.
        Livewire::test(PlanExecutionForm::class, ['trade_plan_id' => $foreignPlan->id])
            ->assertSet('trade_plan_id', null)
            ->assertSet('symbol', '')
            ->set('strategy_version_id', $this->version->id)
            ->set('symbol', 'NIFTY')
            ->set('market', Market::NSE->value)
            ->call('plan')
            ->assertHasNoErrors();

        $execution = StrategyExecution::where('user_id', $this->user->id)->firstOrFail();
        $this->assertNull($execution->trade_plan_id);
    }

    private function planWithScenario(): TradePlan
    {
        $service = app(PreparationService::class);
        $prep = $service->findOrStartForDate($this->user->id, '2026-06-06');
        $plan = $service->addPlan(new TradePlanData(
            dailyPreparationId: $prep->id,
            userId:             $this->user->id,
            symbol:             'BANKNIFTY',
            market:             Market::NSE,
            strategyVersionId:  $this->version->id,
            bias:               MarketBias::Bullish,
        ));
        $service->addScenario(new ScenarioData(
            tradePlanId: $plan->id, userId: $this->user->id, type: ScenarioType::Bullish,
            entry: '100', stop: '95', target: '110',
        ));

        return $plan->refresh()->load('scenarios');
    }

    private function makeStrategyVersion(User $user): StrategyVersion
    {
        $strategy = Strategy::create(['user_id' => $user->id, 'name' => 'S']);

        return StrategyVersion::create([
            'strategy_id' => $strategy->id,
            'version_number' => 1,
            'is_active' => true,
            'effective_from' => now(),
        ]);
    }
}
