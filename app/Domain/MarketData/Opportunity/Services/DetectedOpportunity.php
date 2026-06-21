<?php

namespace App\Domain\MarketData\Opportunity\Services;

use App\Domain\MarketData\Opportunity\Catalog\OpportunityAssessment;
use App\Domain\MarketData\Opportunity\DTOs\OpportunitySetup;

/**
 * OE-1 · the detector's internal pick — the winning setup paired with its assessment.
 * Not a public engine DTO; the engine folds it (plus lifecycle stage + reliability)
 * into the public OpportunityReading.
 */
final readonly class DetectedOpportunity
{
    public function __construct(
        public OpportunitySetup $setup,
        public OpportunityAssessment $assessment,
    ) {}
}
