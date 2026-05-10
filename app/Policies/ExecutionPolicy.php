<?php

namespace App\Policies;

use App\Domain\Execution\Models\StrategyExecution;
use App\Models\User;

class ExecutionPolicy
{
    public function view(User $user, StrategyExecution $execution): bool
    {
        return $user->id === $execution->user_id;
    }

    public function update(User $user, StrategyExecution $execution): bool
    {
        return $user->id === $execution->user_id;
    }

    public function delete(User $user, StrategyExecution $execution): bool
    {
        return $user->id === $execution->user_id;
    }
}
