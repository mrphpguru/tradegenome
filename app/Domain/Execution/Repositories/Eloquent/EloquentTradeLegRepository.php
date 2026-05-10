<?php

namespace App\Domain\Execution\Repositories\Eloquent;

use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Execution\Repositories\Contracts\TradeLegRepository;
use Illuminate\Support\Collection;

final class EloquentTradeLegRepository implements TradeLegRepository
{
    public function create(int $executionId, array $attributes): TradeLeg
    {
        $attributes['strategy_execution_id'] = $executionId;

        return TradeLeg::create($attributes);
    }

    public function forExecution(int $executionId): Collection
    {
        return TradeLeg::query()
            ->where('strategy_execution_id', $executionId)
            ->orderBy('executed_at')
            ->orderBy('id')
            ->get();
    }
}
