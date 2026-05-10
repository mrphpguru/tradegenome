<?php

namespace App\Domain\Strategy\Repositories\Contracts;

use App\Domain\Strategy\DTOs\StrategyData;
use App\Domain\Strategy\Models\Strategy;
use Illuminate\Support\Collection;

interface StrategyRepository
{
    public function create(StrategyData $data): Strategy;

    public function update(Strategy $strategy, array $attributes): Strategy;

    public function findById(int $id): ?Strategy;

    public function findForUser(int $strategyId, int $userId): ?Strategy;

    public function listForUser(int $userId, bool $includeArchived = false): Collection;

    public function archive(Strategy $strategy): Strategy;
}
