<?php

namespace App\Domain\Execution\Repositories\Eloquent;

use App\Domain\Execution\DTOs\ExecutionGroupData;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Repositories\Contracts\ExecutionGroupRepository;
use Illuminate\Support\Collection;

final class EloquentExecutionGroupRepository implements ExecutionGroupRepository
{
    public function create(ExecutionGroupData $data): ExecutionGroup
    {
        return ExecutionGroup::create($data->toArray());
    }

    public function update(ExecutionGroup $group, array $attributes): ExecutionGroup
    {
        $group->fill($attributes);
        $group->save();

        return $group->refresh();
    }

    public function findById(int $id): ?ExecutionGroup
    {
        return ExecutionGroup::find($id);
    }

    public function findForUser(int $id, int $userId): ?ExecutionGroup
    {
        return ExecutionGroup::query()
            ->where('id', $id)
            ->where('user_id', $userId)
            ->first();
    }

    public function withChildren(ExecutionGroup $group): ExecutionGroup
    {
        return $group->load('executions.legs');
    }

    public function listForUser(int $userId, int $limit = 25): Collection
    {
        return ExecutionGroup::query()
            ->where('user_id', $userId)
            ->orderByDesc('decided_at')
            ->limit($limit)
            ->get();
    }
}
