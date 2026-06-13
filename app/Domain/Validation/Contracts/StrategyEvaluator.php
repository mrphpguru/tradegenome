<?php

namespace App\Domain\Validation\Contracts;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\ValueObjects\Ruleset;
use App\Domain\Validation\ValueObjects\Signal;

/**
 * Turns a codified strategy (Mode A) into entry/exit signals over a candle stream
 * (Validation context). Consumes Dataset `Bar`s obtained via DatasetGateway — never
 * storage directly. Implemented in a later phase (V5).
 */
interface StrategyEvaluator
{
    /**
     * @param  Bar[]  $bars  ascending by timestamp
     * @return Signal[]
     */
    public function evaluate(Ruleset $ruleset, array $bars): array;
}
