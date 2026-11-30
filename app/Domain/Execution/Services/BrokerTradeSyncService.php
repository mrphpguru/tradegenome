<?php

namespace App\Domain\Execution\Services;

use App\Domain\Execution\DTOs\AddLegData;
use App\Domain\Execution\DTOs\BrokerFillData;
use App\Domain\Execution\DTOs\BrokerTradeData;
use App\Domain\Execution\DTOs\CloseExecutionData;
use App\Domain\Execution\DTOs\ExecutionPlanData;
use App\Domain\Execution\DTOs\OpenExecutionData;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\FundingWallet;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Enums\SentinelSetup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Repositories\Contracts\StrategyExecutionRepository;
use App\Domain\Execution\Support\PositionMath;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Broker trades into the journal, idempotently (36_COINDCX_ACCOUNT_SYNC.md P2). A trade is found by its dedup_key;
 * only fills whose broker order is not yet on the trade are added, in order, through ExecutionService (plan / open /
 * add leg / close and the orchestrator replay, like every journal trade). Syncing the same trade again changes
 * nothing; a voided trade is never revived. Fees are the broker's actual fees (never pending); times are UTC instants.
 */
final class BrokerTradeSyncService
{
    public const SOURCE_COINDCX = 'coindcx_futures';

    public function __construct(
        private readonly ExecutionService $executions,
        private readonly StrategyExecutionRepository $repository,
    ) {}

    /** @return array{execution: StrategyExecution, added: int} */
    public function sync(int $userId, BrokerTradeData $trade, string $source = self::SOURCE_COINDCX): array
    {
        return DB::transaction(function () use ($userId, $trade, $source): array {
            $execution = StrategyExecution::query()->where('user_id', $userId)->where('dedup_key', $trade->key)
                ->lockForUpdate()->first();
            $added = 0;
            if ($execution === null) {
                $execution = $this->create($userId, $trade, $source);
                $added = 1;
            } elseif ($execution->status === ExecutionStatus::Voided) {
                return ['execution' => $execution, 'added' => 0];
            }
            $known = $execution->legs()->pluck('broker_order_id')->filter()->all();
            foreach ($trade->fills as $fill) {
                if (in_array($fill->orderId, $known, true)) {
                    continue;
                }
                $execution = $this->append($execution->refresh(), $fill);
                $known[] = $fill->orderId;
                $added++;
            }
            $execution = $this->fillPlan($execution->refresh(), $trade);
            $execution = $this->tag($execution, $trade);

            return ['execution' => $execution->refresh(), 'added' => $added];
        });
    }

    private function create(int $userId, BrokerTradeData $trade, string $source): StrategyExecution
    {
        $entry = $trade->fills[0];
        $execution = $this->executions->recordTrade(
            new ExecutionPlanData(userId: $userId, strategyVersionId: $trade->strategyVersionId, symbol: strtoupper($trade->symbol),
                market: Market::Crypto, direction: $trade->direction, plannedAt: $entry->executedAt,
                executionEnvironment: ExecutionEnvironment::Live, plannedQuantity: $entry->quantity, plannedEntry: $entry->price,
                plannedStop: $trade->stop, plannedTarget: $trade->target, currency: 'USDT',
                timeBasis: StrategyExecution::TIME_BASIS_UTC, planRecorded: StrategyExecution::PLAN_RECORDED_AFTER_TRADE),
            new OpenExecutionData(quantity: $entry->quantity, price: $entry->price, executedAt: $entry->executedAt,
                fees: $entry->fee, brokerOrderId: $entry->orderId),
        );

        return $this->repository->update($execution, ['imported_from' => $source, 'dedup_key' => $trade->key]);
    }

    /**
     * The wallet and the trader's setup tag (65_TWO_WALLETS.md, 66_TRADE_SETUP_TAG.md): set when sent, and a newer tag
     * replaces an older one (the trader can change it). Not sent = left as it is; never cleared by a sync.
     */
    private function tag(StrategyExecution $execution, BrokerTradeData $trade): StrategyExecution
    {
        return $this->applyTag($execution, $trade->wallet, $trade->setup, $trade->setupKey);
    }

    /**
     * Tags an already-synced broker trade by its key, whatever its status (an older trade tagged later from Telegram).
     * Null when the user has no trade with that key. A voided trade is left as it is.
     */
    public function tagTrade(int $userId, string $key, SentinelSetup $setup, ?string $setupKey = null, ?string $openedBy = null): ?StrategyExecution
    {
        $execution = StrategyExecution::query()->where('user_id', $userId)->where('dedup_key', $key)->first();
        if ($execution === null || $execution->status === ExecutionStatus::Voided) {
            return $execution;
        }

        return $this->markOpenedBy($this->applyTag($execution, null, $setup, $setupKey), $openedBy);
    }

    /** Who opened it (`sentinel_auto` for a One-click ▶ Place): set once, never changed back to unknown. */
    public function markOpenedBy(StrategyExecution $execution, ?string $openedBy): StrategyExecution
    {
        if ($openedBy === null || $execution->opened_by === $openedBy) {
            return $execution;
        }

        return $this->repository->update($execution, ['opened_by' => $openedBy]);
    }

    private function applyTag(StrategyExecution $execution, ?FundingWallet $wallet, ?SentinelSetup $setup, ?string $setupKey): StrategyExecution
    {
        $set = array_filter([
            'funding_wallet' => $wallet?->value,
            'sentinel_setup' => $setup?->value,
            'sentinel_setup_key' => $setup !== null ? $setupKey : null,
        ], fn ($v) => $v !== null);
        if ($setup !== null && $setupKey === null) {
            $set['sentinel_setup_key'] = null;  // re-tagged to a setup with no alert (own idea): the old link goes
        }
        $changed = array_filter($set, fn ($v, $k) => $execution->getAttribute($k) !== $v, ARRAY_FILTER_USE_BOTH);

        return $changed ? $this->repository->update($execution, $changed) : $execution;
    }

    /**
     * A stop / target placed after the entry (38_COINDCX_LOTS.md: a lot's own orders) is recorded while the trade is
     * open and has none yet. A recorded one is never replaced: it is the plan the trade's R is measured against.
     */
    private function fillPlan(StrategyExecution $execution, BrokerTradeData $trade): StrategyExecution
    {
        if ($execution->status !== ExecutionStatus::Open) {
            return $execution;
        }
        $set = array_filter([
            'planned_stop' => $execution->planned_stop === null ? $trade->stop : null,
            'planned_target' => $execution->planned_target === null ? $trade->target : null,
        ], fn ($v) => $v !== null);

        return $set ? $this->repository->update($execution, $set) : $execution;
    }

    private function append(StrategyExecution $execution, BrokerFillData $fill): StrategyExecution
    {
        if ($execution->status !== ExecutionStatus::Open) {
            throw new InvalidArgumentException("Trade #{$execution->id} is {$execution->status->value}; it cannot take order {$fill->orderId}.");
        }
        $last = $execution->legs()->max('executed_at');
        if ($last !== null && $fill->executedAt->lt(CarbonImmutable::parse($last, 'UTC'))) {
            throw new InvalidArgumentException("Order {$fill->orderId} is before the trade's last fill.");
        }
        $long = $execution->direction === Direction::Long;
        $open = PositionMath::openQuantity($execution->legs()->get());

        if ($fill->kind === LegKind::ScaleIn) {
            $this->executions->addLeg($execution, new AddLegData(kind: LegKind::ScaleIn, side: $long ? LegSide::Buy : LegSide::Sell,
                quantity: $fill->quantity, price: $fill->price, executedAt: $fill->executedAt, fees: $fill->fee, brokerOrderId: $fill->orderId));

            return $execution;
        }
        $cmp = bccomp($fill->quantity, $open, 8);
        if ($cmp > 0 || ($fill->kind === LegKind::PartialExit && $cmp === 0)) {
            throw new InvalidArgumentException("Order {$fill->orderId} closes {$fill->quantity}; {$open} is open.");
        }
        if ($fill->kind === LegKind::PartialExit) {
            $this->executions->addLeg($execution, new AddLegData(kind: LegKind::PartialExit, side: $long ? LegSide::Sell : LegSide::Buy,
                quantity: $fill->quantity, price: $fill->price, executedAt: $fill->executedAt, fees: $fill->fee, brokerOrderId: $fill->orderId));

            return $execution;
        }
        if ($cmp !== 0) {
            throw new InvalidArgumentException("The exit order {$fill->orderId} closes {$fill->quantity}; {$open} is open.");
        }

        return $this->executions->close($execution, new CloseExecutionData(price: $fill->price, executedAt: $fill->executedAt,
            kind: LegKind::Exit, quantity: $fill->quantity, fees: $fill->fee, brokerOrderId: $fill->orderId));
    }
}
