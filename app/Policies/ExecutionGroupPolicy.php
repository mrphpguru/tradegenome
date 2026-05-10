<?php

namespace App\Policies;

use App\Domain\Execution\Models\ExecutionGroup;
use App\Models\User;

class ExecutionGroupPolicy
{
    public function view(User $user, ExecutionGroup $group): bool
    {
        return $user->id === $group->user_id;
    }

    public function update(User $user, ExecutionGroup $group): bool
    {
        return $user->id === $group->user_id;
    }

    public function delete(User $user, ExecutionGroup $group): bool
    {
        return $user->id === $group->user_id;
    }
}
