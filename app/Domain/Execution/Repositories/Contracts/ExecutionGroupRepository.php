<?php

namespace App\Domain\Execution\Repositories\Contracts;

use App\Domain\Execution\DTOs\ExecutionGroupData;
use App\Domain\Execution\Models\ExecutionGroup;
use Illuminate\Support\Collection;

interface ExecutionGroupRepository
{
    public function create(ExecutionGroupData $data): ExecutionGroup;

    public function update(ExecutionGroup $group, array $attributes): ExecutionGroup;

    public function findById(int $id): ?ExecutionGroup;

    public function findForUser(int $id, int $userId): ?ExecutionGroup;

    public function withChildren(ExecutionGroup $group): ExecutionGroup;

    public function listForUser(int $userId, int $limit = 25): Collection;
}
