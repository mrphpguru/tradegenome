<?php

namespace App\Domain\Execution\Services;

use App\Domain\Execution\Actions\AbandonExecutionAction;
use App\Domain\Execution\Actions\AddLegAction;
use App\Domain\Execution\Actions\CancelExecutionAction;
use App\Domain\Execution\Actions\CloseExecutionAction;
use App\Domain\Execution\Actions\OpenExecutionAction;
use App\Domain\Execution\Actions\PlanExecutionAction;
use App\Domain\Execution\Actions\RecordTradeAction;
use App\Domain\Execution\Actions\VoidExecutionAction;
use App\Domain\Execution\DTOs\AddLegData;
use App\Domain\Execution\DTOs\CompletedTradeData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\DTOs\CloseExecutionData;
use App\Domain\Execution\DTOs\ExecutionGroupData;
use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\DTOs\OpenExecutionData;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\WorkflowEvents\Services\WorkflowEventRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Single orchestration entry point for the execution lifecycle.
 *
 * Every public method runs in DB::transaction so partial state changes
 * (e.g. leg insert succeeds but status update fails) cannot persist.
 *
 * This is the only seam where future domain events should fire.
 */
final class ExecutionService
{
    public function __construct(
        private readonly PlanExecutionAction $plan,
        private readonly OpenExecutionAction $open,
        private readonly AddLegAction $addLeg,
        private readonly CloseExecutionAction $close,
        private readonly CancelExecutionAction $cancel,
        private readonly AbandonExecutionAction $abandon,
        private readonly VoidExecutionAction $void,
        private readonly RecordTradeAction $recordTrade,
        private readonly ExecutionGroupService $groups,
        private readonly StrategyExecutionRepository $executions,
        private readonly ExecutionLifecycleOrchestrator $orchestrator,
        private readonly WorkflowEventRecorder $events,
    ) {
    }

    public function plan(ExecutionPlanData $data): StrategyExecution
    {
        $execution = DB::transaction(fn (): StrategyExecution => ($this->plan)($data));

        $this->events->record('execution.planned', $execution->user_id, $execution);

        return $execution;
    }

    /**
     * Trader-facing one-shot: plan + open in a single transaction.
     */
    public function recordTrade(ExecutionPlanData $planData, OpenExecutionData $openData): StrategyExecution
    {
        $execution = DB::transaction(function () use ($planData, $openData): StrategyExecution {
            $execution = ($this->recordTrade)($planData, $openData);

            return $this->orchestrator->replay($execution);
        });

        $this->events->record('execution.planned', $execution->user_id, $execution);
        $this->events->record('execution.opened', $execution->user_id, $execution);

        return $execution;
    }

    /**
     * Log a completed trade: plan + entry fill, then every exit fill in order (partial exits; the last one closes the
     * trade when it flattens the position), all in one transaction, replayed by the orchestrator after each fill.
     */
    public function recordCompletedTrade(CompletedTradeData $data): StrategyExecution
    {
        $execution = DB::transaction(function () use ($data): StrategyExecution {
            $execution = ($this->recordTrade)($data->plan, $data->entry);
            $execution = $this->orchestrator->replay($execution);
            $exitSide = $execution->direction === Direction::Long ? LegSide::Sell : LegSide::Buy;
            $last = count($data->exits) - 1;
            foreach ($data->exits as $i => $exit) {
                if ($i === $last && $data->closesFlat()) {
                    $execution = ($this->close)($execution, new CloseExecutionData(
                        price: $exit['price'], executedAt: $exit['executedAt'], kind: $exit['kind'], quantity: $exit['quantity'],
                        fees: $exit['fees'], brokerOrderId: $exit['brokerOrderId'] ?? null,
                    ));
                } else {
                    ($this->addLeg)($execution, new AddLegData(
                        kind: LegKind::PartialExit, side: $exitSide, quantity: $exit['quantity'], price: $exit['price'],
                        executedAt: $exit['executedAt'], fees: $exit['fees'], brokerOrderId: $exit['brokerOrderId'] ?? null,
                    ));
                }
                $execution = $this->orchestrator->replay($execution->refresh());
            }

            return $execution;
        });

        $this->events->record('execution.planned', $execution->user_id, $execution);
        $this->events->record('execution.opened', $execution->user_id, $execution);
        if ($execution->closed_at !== null) {
            $this->events->record('execution.closed', $execution->user_id, $execution, ['reason' => $data->exits[array_key_last($data->exits)]['kind']->value]);
        }

        return $execution;
    }

    public function open(StrategyExecution $execution, OpenExecutionData $data): StrategyExecution
    {
        $execution = DB::transaction(function () use ($execution, $data): StrategyExecution {
            $execution = ($this->open)($execution, $data);

            return $this->orchestrator->replay($execution);
        });

        $this->events->record('execution.opened', $execution->user_id, $execution);

        return $execution;
    }

    public function addLeg(StrategyExecution $execution, AddLegData $data): TradeLeg
    {
        $leg = DB::transaction(function () use ($execution, $data): TradeLeg {
            $leg = ($this->addLeg)($execution, $data);
            $this->orchestrator->replay($execution);

            return $leg;
        });

        $this->events->record('execution.leg_added', $execution->user_id, $execution, [
            'kind' => $data->kind->value,
            'leg_id' => $leg->id,
        ]);

        return $leg;
    }

    public function close(StrategyExecution $execution, CloseExecutionData $data): StrategyExecution
    {
        $execution = DB::transaction(function () use ($execution, $data): StrategyExecution {
            $execution = ($this->close)($execution, $data);

            return $this->orchestrator->replay($execution);
        });

        $this->events->record('execution.closed', $execution->user_id, $execution, [
            'reason' => $data->kind->value,
        ]);

        return $execution;
    }

    public function cancel(StrategyExecution $execution): StrategyExecution
    {
        $execution = DB::transaction(fn (): StrategyExecution => ($this->cancel)($execution));

        $this->events->record('execution.cancelled', $execution->user_id, $execution);

        return $execution;
    }

    public function abandon(StrategyExecution $execution): StrategyExecution
    {
        $execution = DB::transaction(fn (): StrategyExecution => ($this->abandon)($execution));

        $this->events->record('execution.abandoned', $execution->user_id, $execution);

        return $execution;
    }

    /** Retire a recorded trade that did not happen as recorded (kept, with the reason; analytics skip it). */
    public function void(StrategyExecution $execution, string $reason): StrategyExecution
    {
        $before = $execution->status->value;
        $execution = DB::transaction(fn (): StrategyExecution => ($this->void)($execution, $reason));

        $this->events->record('execution.voided', $execution->user_id, $execution, ['from' => $before, 'reason' => $execution->void_reason]);

        return $execution;
    }

    /**
     * Plan a sibling execution under the same group as $source.
     *
     *   - If $source has no group: create a group, link $source to it, plan sibling in same group.
     *   - If $source already has a group: plan sibling in that group.
     *
     * The sibling can have a different symbol/market/direction — that's the whole point
     * (hedges, spreads, pair trades, calendars, synthetics).
     */
    public function addLinkedExecution(StrategyExecution $source, ExecutionPlanData $data): StrategyExecution
    {
        return DB::transaction(function () use ($source, $data): StrategyExecution {
            if ($source->execution_group_id === null) {
                $group = $this->groups->create(new ExecutionGroupData(
                    userId:            $source->user_id,
                    strategyVersionId: $source->strategy_version_id,
                    decidedAt:         CarbonImmutable::instance($source->planned_at),
                    label:             $source->symbol.' + '.$data->symbol,
                ));

                $source = $this->executions->update($source, [
                    'execution_group_id' => $group->id,
                ]);

                $groupId = $group->id;
            } else {
                $groupId = $source->execution_group_id;
            }

            return ($this->plan)($data->withGroup($groupId));
        });
    }
}
