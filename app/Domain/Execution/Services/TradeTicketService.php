<?php

namespace App\Domain\Execution\Services;

use App\Domain\Execution\DTOs\AddLegData;
use App\Domain\Execution\DTOs\CloseExecutionData;
use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\DTOs\OpenExecutionData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Execution\Support\PositionMath;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The trade ticket (33_JOURNAL_TRADE_REVIEW.md §8): fills captured while trading, from the Sentinel chart, through
 * ExecutionService — the same plan / open / add-leg / close path and orchestrator replay as every journal trade. A
 * fill sent without a fee is stored with fees_pending (fees null, P&L before fees) until the actual broker fee is
 * entered with setFee(). Times are UTC instants (time_basis = utc).
 */
final class TradeTicketService
{
    public function __construct(
        private readonly ExecutionService $executions,
        private readonly ExecutionLifecycleOrchestrator $orchestrator,
    ) {
    }

    public function open(int $userId, int $strategyVersionId, string $symbol, Direction $direction, string $quantity, string $price,
                         CarbonImmutable $at, ?string $fee, ?string $stop, ?string $target, ExecutionEnvironment $env,
                         ?string $orderId = null): StrategyExecution
    {
        return DB::transaction(function () use ($userId, $strategyVersionId, $symbol, $direction, $quantity, $price, $at, $fee, $stop, $target, $env, $orderId) {
            $execution = $this->executions->recordTrade(
                new ExecutionPlanData(userId: $userId, strategyVersionId: $strategyVersionId, symbol: strtoupper($symbol),
                    market: Market::Crypto, direction: $direction, plannedAt: $at, executionEnvironment: $env,
                    plannedQuantity: $quantity, plannedEntry: $price, plannedStop: $stop, plannedTarget: $target, currency: 'USDT',
                    timeBasis: StrategyExecution::TIME_BASIS_UTC, planRecorded: StrategyExecution::PLAN_RECORDED_AT_ENTRY),
                new OpenExecutionData(quantity: $quantity, price: $price, executedAt: $at, fees: $fee, brokerOrderId: $orderId),
            );
            $this->markPending($execution, $fee);

            return $execution->refresh();
        });
    }

    /** An exit fill: a partial exit while quantity stays open, the closing fill when it flattens the position. */
    public function exit(StrategyExecution $execution, string $quantity, string $price, CarbonImmutable $at, ?string $fee,
                         LegKind $kind = LegKind::Exit, ?string $orderId = null): StrategyExecution
    {
        if ($execution->status !== ExecutionStatus::Open) {
            throw new InvalidArgumentException('The trade is not open.');
        }
        $open = $this->openQuantity($execution);
        $cmp = bccomp($quantity, $open, 8);
        if ($cmp > 0) {
            throw new InvalidArgumentException("Only {$open} is open.");
        }
        $last = $execution->legs()->max('executed_at');
        if ($last !== null && $at->lt(CarbonImmutable::parse($last, 'UTC'))) {
            throw new InvalidArgumentException('The exit is before the previous fill.');
        }

        return DB::transaction(function () use ($execution, $quantity, $price, $at, $fee, $kind, $orderId, $cmp) {
            if ($cmp === 0) {
                $execution = $this->executions->close($execution, new CloseExecutionData(price: $price, executedAt: $at,
                    kind: in_array($kind, [LegKind::Exit, LegKind::Target, LegKind::Stop], true) ? $kind : LegKind::Exit,
                    quantity: $quantity, fees: $fee, brokerOrderId: $orderId));
            } else {
                $this->executions->addLeg($execution, new AddLegData(kind: LegKind::PartialExit,
                    side: $execution->direction === Direction::Long ? LegSide::Sell : LegSide::Buy, quantity: $quantity,
                    price: $price, executedAt: $at, fees: $fee, brokerOrderId: $orderId));
            }
            $this->markPending($execution, $fee);

            return $execution->refresh();
        });
    }

    /** The actual broker fee of a fill captured without one; the orchestrator replays the trade's outcome. */
    public function setFee(TradeLeg $leg, string $fee): TradeLeg
    {
        if (! $leg->fees_pending) {
            throw new InvalidArgumentException('This fill already has its fee.');
        }
        DB::transaction(function () use ($leg, $fee) {
            $leg->forceFill(['fees' => $fee, 'fees_pending' => false])->save();
            $this->orchestrator->replay($leg->execution()->firstOrFail());
        });

        return $leg->refresh();
    }

    public function openQuantity(StrategyExecution $execution): string
    {
        return PositionMath::openQuantity($execution->legs()->get());
    }

    private function markPending(StrategyExecution $execution, ?string $fee): void
    {
        if ($fee !== null) {
            return;
        }
        $leg = $execution->legs()->reorder()->orderByDesc('executed_at')->orderByDesc('id')->first();
        $leg?->forceFill(['fees_pending' => true])->save();
    }
}
