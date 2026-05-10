<?php

namespace Tests\Feature\Domain\Execution;

use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Execution\DTOs\AddLegData;
use App\Domain\Execution\DTOs\CloseExecutionData;
use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\DTOs\OpenExecutionData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Execution\Services\ExecutionLifecycleOrchestrator;
use App\Domain\Execution\Services\ExecutionService;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExecutionLifecycleOrchestrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_profit_runner_close_generates_signals_and_review_draft(): void
    {
        $service = app(ExecutionService::class);
        $version = $this->makeStrategyVersion();
        $now = CarbonImmutable::parse('2026-05-10 09:00:00');

        $execution = $service->plan(new ExecutionPlanData(
            userId: $version->strategy->user_id,
            strategyVersionId: $version->id,
            symbol: 'TEST',
            market: Market::MCX,
            direction: Direction::Long,
            plannedAt: $now,
            plannedQuantity: '100',
            plannedEntry: '100.00',
            plannedStop: '95.00',
        ));

        $execution = $service->open($execution, new OpenExecutionData(
            quantity: '100',
            price: '100.00',
            executedAt: $now->addMinutes(5),
            fees: '0',
        ));

        $service->addLeg($execution, new AddLegData(
            kind: LegKind::PartialExit,
            side: LegSide::Sell,
            quantity: '40',
            price: '105.00',
            executedAt: $now->addHour(),
            fees: '0',
        ));

        $execution = $service->close($execution->refresh(), new CloseExecutionData(
            price: '110.00',
            executedAt: $now->addHours(2),
            fees: '0',
        ));

        $this->assertSame('800.00000000', (string) $execution->realized_pnl);

        $signal = BehavioralSignal::query()
            ->where('strategy_execution_id', $execution->id)
            ->where('type', BehavioralSignalType::PartialProfitTaken->value)
            ->first();

        $this->assertNotNull($signal);
        $this->assertSame(BehavioralSignalStatus::Detected, $signal->status);
        $this->assertSame('40.00000000', $signal->evidence['partial_exit_quantity']);

        $review = ExecutionReview::query()->where('strategy_execution_id', $execution->id)->first();
        $this->assertNotNull($review);
        $this->assertSame(ExecutionReviewStatus::Draft, $review->status);
        $this->assertNull($review->current_version_id);
    }

    public function test_replay_is_idempotent_for_generated_signals_and_review_draft(): void
    {
        $execution = $this->closedOversizedExecution();
        $orchestrator = app(ExecutionLifecycleOrchestrator::class);

        $orchestrator->replay($execution);
        $orchestrator->replay($execution->refresh());

        $this->assertSame(1, BehavioralSignal::query()
            ->where('strategy_execution_id', $execution->id)
            ->where('type', BehavioralSignalType::OversizedPosition->value)
            ->count());

        $this->assertSame(1, ExecutionReview::query()
            ->where('strategy_execution_id', $execution->id)
            ->count());
    }

    public function test_leg_correction_supersedes_stale_generated_signal_without_touching_review_versions(): void
    {
        $execution = $this->closedOversizedExecution();
        $orchestrator = app(ExecutionLifecycleOrchestrator::class);

        $orchestrator->replay($execution);

        $oldSignal = BehavioralSignal::query()
            ->where('strategy_execution_id', $execution->id)
            ->where('type', BehavioralSignalType::OversizedPosition->value)
            ->firstOrFail();

        app(\App\Domain\Review\Actions\SubmitExecutionReviewAction::class)(
            $execution->refresh(),
            new \App\Domain\Review\DTOs\ExecutionReviewData(
                followedPlan: \App\Domain\Review\Enums\PlanAdherenceAnswer::Yes,
                lessonLearned: 'I believed the added size was valid.',
            ),
        );

        TradeLeg::query()
            ->where('strategy_execution_id', $execution->id)
            ->where('kind', LegKind::Entry->value)
            ->firstOrFail()
            ->update(['quantity' => '75.00000000']);

        TradeLeg::query()
            ->where('strategy_execution_id', $execution->id)
            ->where('kind', LegKind::Exit->value)
            ->firstOrFail()
            ->update(['quantity' => '100.00000000']);

        $orchestrator->replay($execution->refresh());

        $oldSignal->refresh();
        $this->assertSame(BehavioralSignalStatus::Superseded, $oldSignal->status);
        $this->assertNotNull($oldSignal->superseded_at);

        $this->assertSame(0, BehavioralSignal::query()
            ->where('strategy_execution_id', $execution->id)
            ->where('type', BehavioralSignalType::OversizedPosition->value)
            ->whereIn('status', [
                BehavioralSignalStatus::Detected->value,
                BehavioralSignalStatus::Provisional->value,
            ])
            ->count());

        $review = ExecutionReview::query()->where('strategy_execution_id', $execution->id)->firstOrFail();
        $this->assertSame(1, $review->versions()->count());
    }

    private function closedOversizedExecution(): StrategyExecution
    {
        $service = app(ExecutionService::class);
        $version = $this->makeStrategyVersion();
        $now = CarbonImmutable::parse('2026-05-10 09:00:00');

        $execution = $service->plan(new ExecutionPlanData(
            userId: $version->strategy->user_id,
            strategyVersionId: $version->id,
            symbol: 'TEST',
            market: Market::MCX,
            direction: Direction::Long,
            plannedAt: $now,
            plannedQuantity: '100',
            plannedEntry: '100.00',
            plannedStop: '95.00',
        ));

        $execution = $service->open($execution, new OpenExecutionData(
            quantity: '100',
            price: '100.00',
            executedAt: $now->addMinutes(5),
            fees: '0',
        ));

        $service->addLeg($execution, new AddLegData(
            kind: LegKind::ScaleIn,
            side: LegSide::Buy,
            quantity: '25',
            price: '105.00',
            executedAt: $now->addHour(),
            fees: '0',
        ));

        return $service->close($execution->refresh(), new CloseExecutionData(
            price: '110.00',
            executedAt: $now->addHours(2),
            fees: '0',
        ));
    }

    private function makeStrategyVersion(): StrategyVersion
    {
        $user = User::factory()->create();
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name' => 'Lifecycle Strategy',
        ]);

        return StrategyVersion::create([
            'strategy_id' => $strategy->id,
            'version_number' => 1,
            'is_active' => true,
            'effective_from' => now(),
        ]);
    }
}
