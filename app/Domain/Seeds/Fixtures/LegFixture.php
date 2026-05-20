<?php

namespace App\Domain\Seeds\Fixtures;

use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Seeds\Support\ProvenanceRecorder;
use Carbon\CarbonImmutable;

final class LegFixture
{
    public function __construct(private readonly ProvenanceRecorder $recorder)
    {
    }

    public function create(
        StrategyExecution $execution,
        LegKind $kind,
        LegSide $side,
        float $quantity,
        float $price,
        CarbonImmutable $executedAt,
        string $scenario,
        string $persona,
        ?float $fees = null,
        ?string $notes = null,
        array $payload = [],
    ): TradeLeg {
        $leg = TradeLeg::query()->create([
            'strategy_execution_id' => $execution->id,
            'kind'                  => $kind->value,
            'side'                  => $side->value,
            'quantity'              => $quantity,
            'price'                 => $price,
            'fees'                  => $fees,
            'executed_at'           => $executedAt,
            'notes'                 => $notes,
            'created_at'            => $executedAt,
            'updated_at'            => $executedAt,
        ]);

        $this->recorder->record($leg, $scenario, $persona, $payload, $executedAt);

        return $leg;
    }
}
