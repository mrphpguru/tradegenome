<?php

namespace App\Domain\MarketData\Opportunity\Services;

use App\Domain\MarketData\DTOs\MarketFeatures;
use App\Domain\MarketData\DTOs\MarketStateResult;
use App\Domain\MarketData\Opportunity\Catalog\OpportunityCatalog;

/**
 * OE-1 · selects the single best opportunity for the current environment. Pure and
 * deterministic — depends only on the MSE result + feature vector (no DB, no clock).
 *
 * Order of operations (the gates the build sequence calls for):
 *   1. MSE Unknown short-circuit — no environment, no opportunity.
 *   2. State gating — only setups whose validStates include the committed MSE state.
 *   3. Setup-fit scoring — each gated setup's intrinsic fit via its assessor.
 *   4. Argmax — the highest-fit setup wins (selection is by intrinsic fit, so it stays
 *      independent of the trader's record — that keeps detection deterministic).
 *   5. NoOpportunity floor — if the best fit is below the floor, return null.
 */
final class OpportunityDetector
{
    /** Minimum fit a setup must reach to be shown at all. */
    public const FLOOR = 0.40;

    public function __construct(
        private readonly OpportunityCatalog $catalog,
    ) {}

    public function detect(MarketStateResult $state, MarketFeatures $features): ?DetectedOpportunity
    {
        if (! $state->primary->state->isClassified()) {
            return null; // (1) MSE Unknown short-circuit
        }

        $best = null;
        $bestFit = -1.0;

        foreach ($this->catalog->all() as $setup) {
            if (! $setup->appliesTo($state->primary->state)) {
                continue; // (2) state gating
            }

            $assessment = $setup->assess($state, $features); // (3) setup-fit scoring

            if ($assessment->fit > $bestFit) {            // (4) argmax by fit
                $bestFit = $assessment->fit;
                $best = new DetectedOpportunity($setup, $assessment);
            }
        }

        if ($best === null || $bestFit < self::FLOOR) {
            return null; // (5) NoOpportunity floor
        }

        return $best;
    }
}
