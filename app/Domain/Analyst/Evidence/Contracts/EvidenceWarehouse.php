<?php

namespace App\Domain\Analyst\Evidence\Contracts;

use App\Domain\Analyst\Evidence\ValueObjects\EvidenceContext;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use Carbon\CarbonImmutable;

/**
 * The only path from the platform to market data. Implementations must return material recorded at
 * or before $asOf and nothing later — that constraint is what makes Replay and Backtest the same
 * code path as the live card.
 */
interface EvidenceWarehouse
{
    public function contextFor(EvidenceSubject $subject, CarbonImmutable $asOf): EvidenceContext;
}
