<?php

namespace App\Domain\Execution\Services;

use App\Domain\Execution\Actions\CancelGroupPlannedExecutionsAction;
use App\Domain\Execution\Actions\CreateExecutionGroupAction;
use App\Domain\Execution\Actions\UpdateExecutionGroupNotesAction;
use App\Domain\Execution\DTOs\ExecutionGroupData;
use App\Domain\Execution\Models\ExecutionGroup;
use Illuminate\Support\Facades\DB;

final class ExecutionGroupService
{
    public function __construct(
        private readonly CreateExecutionGroupAction $createGroup,
        private readonly UpdateExecutionGroupNotesAction $updateNotes,
        private readonly CancelGroupPlannedExecutionsAction $cancelPlanned,
    ) {
    }

    public function create(ExecutionGroupData $data): ExecutionGroup
    {
        return DB::transaction(fn (): ExecutionGroup => ($this->createGroup)($data));
    }

    public function updateNotes(ExecutionGroup $group, ?string $label, ?string $notes): ExecutionGroup
    {
        return DB::transaction(fn (): ExecutionGroup => ($this->updateNotes)($group, $label, $notes));
    }

    public function cancelAllPlanned(ExecutionGroup $group): int
    {
        return DB::transaction(fn (): int => ($this->cancelPlanned)($group));
    }
}
