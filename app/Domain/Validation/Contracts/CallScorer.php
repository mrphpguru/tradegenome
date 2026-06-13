<?php

namespace App\Domain\Validation\Contracts;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\DTOs\CallOutcome;
use App\Domain\Validation\ValueObjects\CallSpec;

/**
 * Scores an influencer call (Mode B) against the candles that followed it (Validation
 * context): realized return, excursions, scored Outcome. Bars come via DatasetGateway.
 * Implemented in V3.
 */
interface CallScorer
{
    /**
     * @param  Bar[]  $forwardBars  candles at/after the call, ascending by timestamp
     */
    public function score(CallSpec $call, array $forwardBars): CallOutcome;
}
