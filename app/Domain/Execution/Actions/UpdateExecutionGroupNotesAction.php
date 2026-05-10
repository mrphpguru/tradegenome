<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Repositories\Contracts\ExecutionGroupRepository;

final class UpdateExecutionGroupNotesAction
{
    public function __construct(
        private readonly ExecutionGroupRepository $groups,
    ) {
    }

    public function __invoke(ExecutionGroup $group, ?string $label, ?string $notes): ExecutionGroup
    {
        return $this->groups->update($group, [
            'label' => $label,
            'notes' => $notes,
        ]);
    }
}
