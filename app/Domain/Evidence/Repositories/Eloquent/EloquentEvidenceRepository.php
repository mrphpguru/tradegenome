<?php

namespace App\Domain\Evidence\Repositories\Eloquent;

use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Domain\Evidence\Repositories\Contracts\EvidenceRepository;
use Illuminate\Support\Collection;

final class EloquentEvidenceRepository implements EvidenceRepository
{
    public function forExecution(int $executionId, int $userId): Collection
    {
        return ExecutionEvidence::query()
            ->where('strategy_execution_id', $executionId)
            ->where('user_id', $userId)
            ->orderBy('captured_at')
            ->orderBy('id')
            ->get();
    }

    public function findForUser(int $evidenceId, int $userId): ?ExecutionEvidence
    {
        return ExecutionEvidence::query()
            ->where('id', $evidenceId)
            ->where('user_id', $userId)
            ->first();
    }
}
