<?php

namespace App\Domain\Strategy\Repositories\Eloquent;

use App\Domain\Strategy\DTOs\StrategyData;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Repositories\Contracts\StrategyRepository;
use Illuminate\Support\Collection;

final class EloquentStrategyRepository implements StrategyRepository
{
    public function create(StrategyData $data): Strategy
    {
        return Strategy::create($data->toArray());
    }

    public function update(Strategy $strategy, array $attributes): Strategy
    {
        $strategy->fill($attributes);
        $strategy->save();

        return $strategy->refresh();
    }

    public function findById(int $id): ?Strategy
    {
        return Strategy::find($id);
    }

    public function findForUser(int $strategyId, int $userId): ?Strategy
    {
        return Strategy::query()
            ->where('id', $strategyId)
            ->where('user_id', $userId)
            ->first();
    }

    public function listForUser(int $userId, bool $includeArchived = false): Collection
    {
        return Strategy::query()
            ->where('user_id', $userId)
            ->when(! $includeArchived, fn ($q) => $q->whereNull('archived_at'))
            ->orderBy('name')
            ->get();
    }

    public function archive(Strategy $strategy): Strategy
    {
        return $this->update($strategy, ['archived_at' => now()]);
    }
}
