<?php

namespace App\Domain\Analyst\Evidence\Contracts;

use App\Domain\Analyst\Evidence\DTOs\EvidenceSnapshot;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use Carbon\CarbonImmutable;

/**
 * The primary port. One code path for every consumer:
 *   Evidence Card  → asOf = now
 *   Replay         → asOf = a past moment
 *   Backtest       → asOf iterated across a session
 *   AI Review      → asOf = the moment of a fill
 *   Execution stamping → asOf = fill time (non-backfillable; wire early)
 */
interface EvidenceQuery
{
    public function for(EvidenceSubject $subject, CarbonImmutable $asOf): EvidenceSnapshot;
}
