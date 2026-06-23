<?php

namespace App\Domain\MarketData\Opportunity\Services;

use App\Domain\MarketData\Opportunity\Enums\OpportunityStage;
use Carbon\CarbonImmutable;

/**
 * OE-1 · the lifecycle's verdict for one tick — the stage, progress within it, and
 * the anchor time the regime behind the opportunity began.
 */
final readonly class StageResult
{
    public function __construct(
        public OpportunityStage $stage,
        public float $progress,        // 0..1 within the current stage
        public CarbonImmutable $since,
    ) {}
}
