<?php

namespace App\Domain\Seeds\Fixtures;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Seeds\Support\ProvenanceRecorder;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;

final class ExecutionFixture
{
    public function __construct(private readonly ProvenanceRecorder $recorder)
    {
    }

    public function create(
        User $user,
        StrategyVersion $version,
        string $symbol,
        Market $market,
        Direction $direction,
        CarbonImmutable $plannedAt,
        ?CarbonImmutable $openedAt,
        ?CarbonImmutable $closedAt,
        ExecutionStatus $status,
        ?float $plannedQuantity,
        ?float $plannedEntry,
        ?float $plannedStop,
        ?float $plannedTarget,
        ?float $realizedPnl,
        ?float $realizedR,
        string $scenario,
        string $persona,
        ExecutionEnvironment $environment = ExecutionEnvironment::Live,
        array $payload = [],
    ): StrategyExecution {
        $execution = StrategyExecution::query()->create([
            'user_id'              => $user->id,
            'strategy_version_id'  => $version->id,
            'symbol'               => $symbol,
            'market'               => $market->value,
            'direction'            => $direction->value,
            'execution_environment'=> $environment->value,
            'planned_quantity'     => $plannedQuantity,
            'planned_entry'        => $plannedEntry,
            'planned_stop'         => $plannedStop,
            'planned_target'       => $plannedTarget,
            'realized_pnl'         => $realizedPnl,
            'realized_r'           => $realizedR,
            'status'               => $status->value,
            'planned_at'           => $plannedAt,
            'opened_at'            => $openedAt,
            'closed_at'            => $closedAt,
            'created_at'           => $plannedAt,
            'updated_at'           => $closedAt ?? $openedAt ?? $plannedAt,
        ]);

        $this->recorder->record($execution, $scenario, $persona, $payload, $plannedAt);

        return $execution;
    }
}
