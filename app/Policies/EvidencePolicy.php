<?php

namespace App\Policies;

use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Models\User;

class EvidencePolicy
{
    public function view(User $user, ExecutionEvidence $evidence): bool
    {
        return $user->id === $evidence->user_id;
    }

    public function delete(User $user, ExecutionEvidence $evidence): bool
    {
        return $user->id === $evidence->user_id;
    }
}
