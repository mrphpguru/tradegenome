<?php

namespace App\Domain\Execution\Repositories\Contracts;

use App\Domain\Execution\Models\TradeLeg;
use Illuminate\Support\Collection;

interface TradeLegRepository
{
    public function create(int $executionId, array $attributes): TradeLeg;

    public function forExecution(int $executionId): Collection;
}
