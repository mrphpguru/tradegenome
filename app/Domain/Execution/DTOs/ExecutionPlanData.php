<?php

namespace App\Domain\Execution\DTOs;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\MarketRegime;
use App\Domain\Execution\Enums\SessionType;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;

final class ExecutionPlanData
{
    public function __construct(
        public readonly int $userId,
        public readonly int $strategyVersionId,
        public readonly string $symbol,
        public readonly Market $market,
        public readonly Direction $direction,
        public readonly CarbonImmutable $plannedAt,
        public readonly ExecutionEnvironment $executionEnvironment = ExecutionEnvironment::Live,
        public readonly ?SessionType $sessionType = null,
        public readonly ?MarketRegime $marketRegime = null,
        public readonly ?string $plannedQuantity = null,
        public readonly ?string $plannedEntry = null,
        public readonly ?string $plannedStop = null,
        public readonly ?string $plannedTarget = null,
        public readonly ?int $executionGroupId = null,
        public readonly ?int $tradePlanId = null,
        public readonly ?string $currency = null,
        public readonly ?string $timeBasis = null,
        public readonly ?string $planRecorded = null,
    ) {
    }

    public function toArray(): array
    {
        return [
            'user_id'               => $this->userId,
            'strategy_version_id'   => $this->strategyVersionId,
            'execution_group_id'    => $this->executionGroupId,
            'trade_plan_id'         => $this->tradePlanId,
            'symbol'                => $this->symbol,
            'market'                => $this->market->value,
            'direction'             => $this->direction->value,
            'session_type'          => $this->sessionType?->value,
            'market_regime'         => $this->marketRegime?->value,
            'execution_environment' => $this->executionEnvironment->value,
            'planned_quantity'      => $this->plannedQuantity,
            'planned_entry'         => $this->plannedEntry,
            'planned_stop'          => $this->plannedStop,
            'planned_target'        => $this->plannedTarget,
            'planned_at'            => $this->plannedAt,
            'currency'              => $this->currency,
            'time_basis'            => $this->timeBasis,
            'plan_recorded'         => $this->planRecorded,
        ];
    }

    public function withGroup(int $groupId): self
    {
        return new self(
            userId:               $this->userId,
            strategyVersionId:    $this->strategyVersionId,
            symbol:               $this->symbol,
            market:               $this->market,
            direction:            $this->direction,
            plannedAt:            $this->plannedAt,
            executionEnvironment: $this->executionEnvironment,
            sessionType:          $this->sessionType,
            marketRegime:         $this->marketRegime,
            plannedQuantity:      $this->plannedQuantity,
            plannedEntry:         $this->plannedEntry,
            plannedStop:          $this->plannedStop,
            plannedTarget:        $this->plannedTarget,
            executionGroupId:     $groupId,
            tradePlanId:          $this->tradePlanId,
            currency:             $this->currency,
            timeBasis:            $this->timeBasis,
            planRecorded:         $this->planRecorded,
        );
    }
}
