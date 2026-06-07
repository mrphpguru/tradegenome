<?php

namespace Tests\Feature\Domain\Preparation;

use App\Domain\Preparation\DTOs\DailyPreparationData;
use App\Domain\Preparation\DTOs\ScenarioData;
use App\Domain\Preparation\DTOs\TradePlanData;
use App\Domain\Preparation\Enums\MarketBias;
use App\Domain\Preparation\Enums\ScenarioType;
use App\Domain\Preparation\Models\TradePlanScenario;
use App\Domain\Preparation\Repositories\Contracts\PreparationRepository;
use App\Domain\Preparation\Services\PreparationService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PreparationServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private PreparationService $service;
    private PreparationRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['timezone' => 'Asia/Kolkata']);
        $this->service = app(PreparationService::class);
        $this->repo = app(PreparationRepository::class);
    }

    public function test_upsert_is_idempotent_by_user_and_date(): void
    {
        $first = $this->service->savePreparation(new DailyPreparationData(
            userId: $this->user->id, prepDate: '2026-06-06', marketBias: MarketBias::Bullish, biasConfidence: 60,
        ));

        $second = $this->service->savePreparation(new DailyPreparationData(
            userId: $this->user->id, prepDate: '2026-06-06', marketBias: MarketBias::Bearish, biasConfidence: 80,
        ));

        $this->assertSame($first->id, $second->id);
        $this->assertSame(MarketBias::Bearish, $second->refresh()->market_bias);
        $this->assertDatabaseCount('daily_preparations', 1);
    }

    public function test_find_or_start_creates_an_empty_prep(): void
    {
        $prep = $this->service->findOrStartForDate($this->user->id, '2026-06-06');

        $this->assertNotNull($prep->id);
        $this->assertNull($prep->market_bias);
        $this->assertDatabaseHas('daily_preparations', [
            'user_id' => $this->user->id, 'prep_date' => '2026-06-06',
        ]);
    }

    public function test_add_plan_and_scenario_persist_under_the_preparation(): void
    {
        $prep = $this->service->findOrStartForDate($this->user->id, '2026-06-06');

        $plan = $this->service->addPlan(new TradePlanData(
            dailyPreparationId: $prep->id, userId: $this->user->id, symbol: 'BANKNIFTY', bias: MarketBias::Bullish,
        ));

        $this->service->addScenario(new ScenarioData(
            tradePlanId: $plan->id, userId: $this->user->id, type: ScenarioType::Bullish,
            entry: '100', stop: '95', target: '110',
        ));

        $this->assertDatabaseHas('trade_plans', ['id' => $plan->id, 'symbol' => 'BANKNIFTY']);
        $this->assertSame(1, $plan->scenarios()->count());
    }

    public function test_scenario_risk_reward_is_truncated_not_rounded(): void
    {
        $scenario = new TradePlanScenario([
            'entry' => '100', 'stop' => '97', 'target' => '110',
        ]);

        // risk = 3, reward = 10 → 3.333… → truncated to 3.33
        $this->assertSame('3.33', $scenario->riskReward());
    }

    public function test_repository_scopes_plan_lookup_by_user(): void
    {
        $other = User::factory()->create();
        $prep = $this->service->findOrStartForDate($this->user->id, '2026-06-06');
        $plan = $this->service->addPlan(new TradePlanData(
            dailyPreparationId: $prep->id, userId: $this->user->id, symbol: 'NIFTY',
        ));

        $this->assertNull($this->repo->findPlanForUser($plan->id, $other->id));
        $this->assertNotNull($this->repo->findPlanForUser($plan->id, $this->user->id));
    }
}
