<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Execution\DTOs\ExecutionGroupData;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Repositories\Contracts\ExecutionGroupRepository;

final class CreateExecutionGroupAction
{
    public function __construct(
        private readonly ExecutionGroupRepository $groups,
    ) {
    }

    public function __invoke(ExecutionGroupData $data): ExecutionGroup
    {
        return $this->groups->create($data);
    }
}
