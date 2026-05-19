<?php

namespace Tests\Feature\Domain\Execution;

use App\Domain\Execution\DTOs\CloseExecutionData;
use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\DTOs\OpenExecutionData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Execution\Services\ExecutionLifecycleOrchestrator;
use App\Domain\Execution\Services\ExecutionService;
use App\Domain\Strategy\Models\Strategy;

// `subject_type` is stored as a short logical name by WorkflowEventRecorder,
// not the model FQN. The 'execution' alias maps to StrategyExecution.
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase AN-1 step 8: `execution.replay_mutated` workflow-event audit hook.
 *
 * Locks in the policy from docs/ANALYTICS_FOUNDATION.md §9 Rule 3:
 *
 *   - Initial close: realized_pnl materializes for the first time. No event.
 *   - Idempotent re-replay: no values change. No event.
 *   - Retroactive mutation: a leg is added/edited post-close, replay updates
 *     realized_pnl and/or realized_r → event fires with before/after context.
 */
class ReplayMutationAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_close_does_not_fire_replay_mutated(): void
    {
        $execution = $this->planOpenAndClose();

        $this->assertSame(
            0,
            $this->countReplayMutatedFor($execution),
            'first close materializes realized_pnl; not a retroactive mutation',
        );
    }

    public function test_idempotent_re_replay_does_not_fire_replay_mutated(): void
    {
        $execution = $this->planOpenAndClose();

        // Re-run the orchestrator on the SAME state. Nothing changed, so
        // persistClosedMetrics short-circuits before the audit event.
        app(ExecutionLifecycleOrchestrator::class)->replay($execution->refresh());

        $this->assertSame(
            0,
            $this->countReplayMutatedFor($execution),
            'no leg change → no audit event',
        );
    }

    public function test_re_replay_after_adding_a_leg_post_close_fires_event_with_before_after_context(): void
    {
        $execution = $this->planOpenAndClose();

        // Capture the post-close baseline so we can assert against it.
        $previousPnl = (string) $execution->refresh()->realized_pnl;
        $previousR   = (string) $execution->realized_r;

        // Correct the existing exit leg's fill price (simulates a data
        // fix from broker reconciliation — e.g. the original 105.00 was
        // wrong, the real fill was 115.00). Preserves leg-matching
        // invariants but changes net P&L. Exactly the scenario this
        // audit event exists for.
        $exitLeg = $execution->legs()
            ->where('kind', LegKind::Exit->value)
            ->firstOrFail();
        $exitLeg->price = '115.00';
        $exitLeg->save();

        // Drive a re-replay directly.
        app(ExecutionLifecycleOrchestrator::class)->replay($execution->refresh());

        $event = WorkflowEvent::query()
            ->where('event_type', 'execution.replay_mutated')
            ->where('subject_type', 'execution')
            ->where('subject_id', $execution->id)
            ->first();

        $this->assertNotNull($event, 'replay_mutated event must be recorded');
        $this->assertSame($execution->user_id, $event->user_id);

        $context = $event->context;
        $this->assertSame($previousPnl, (string) $context['previous_pnl']);
        $this->assertSame($previousR,   (string) $context['previous_r']);

        // The new values reflect the updated execution after replay.
        $execution->refresh();
        $this->assertSame((string) $execution->realized_pnl, (string) $context['new_pnl']);
        $this->assertSame((string) $execution->realized_r,   (string) $context['new_r']);

        // And the values genuinely changed.
        $this->assertNotSame($context['previous_pnl'], $context['new_pnl']);
    }

    /** Helpers ----------------------------------------------- */

    private function planOpenAndClose(): StrategyExecution
    {
        $service = app(ExecutionService::class);
        $version = $this->makeStrategyVersion();
        $now = CarbonImmutable::parse('2026-05-10 09:00:00');

        $execution = $service->plan(new ExecutionPlanData(
            userId:            $version->strategy->user_id,
            strategyVersionId: $version->id,
            symbol:            'TEST',
            market:            Market::MCX,
            direction:         Direction::Long,
            plannedAt:         $now,
            plannedQuantity:   '100',
            plannedEntry:      '100.00',
            plannedStop:       '95.00',
        ));

        $execution = $service->open($execution, new OpenExecutionData(
            quantity:   '100',
            price:      '100.00',
            executedAt: $now->addMinutes(5),
            fees:       '0',
        ));

        return $service->close($execution, new CloseExecutionData(
            price:      '105.00',
            executedAt: $now->addMinutes(60),
            kind:       LegKind::Exit,
            fees:       '0',
        ));
    }

    private function countReplayMutatedFor(StrategyExecution $execution): int
    {
        return WorkflowEvent::query()
            ->where('event_type', 'execution.replay_mutated')
            ->where('subject_type', 'execution')
            ->where('subject_id', $execution->id)
            ->count();
    }

    private function makeStrategyVersion(): StrategyVersion
    {
        $user = User::factory()->create();
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name'    => 'Replay Audit Strategy',
        ]);

        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);
    }
}
