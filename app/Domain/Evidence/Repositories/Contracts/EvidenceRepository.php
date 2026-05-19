<?php

namespace App\Domain\Evidence\Repositories\Contracts;

use App\Domain\Evidence\Models\ExecutionEvidence;
use Illuminate\Support\Collection;

interface EvidenceRepository
{
    /**
     * Evidence rows for a single execution, scoped to the owning user, sorted
     * by captured_at ascending so the timeline reads in chronological order.
     *
     * @return Collection<int, ExecutionEvidence>
     */
    public function forExecution(int $executionId, int $userId): Collection;

    public function findForUser(int $evidenceId, int $userId): ?ExecutionEvidence;
}
