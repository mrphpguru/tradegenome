<?php

namespace App\Domain\Validation\Contracts;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\Enums\Regime;

/**
 * Classifies the market regime from a candle window (Validation context). Validation owns
 * this — it operates on Dataset `Bar`s read via the gateway, deliberately NOT importing the
 * MD-3 RegimeClassifier (keeps the boundary clean; owner decision 2026-06-13). Implemented in V3.
 */
interface RegimeClassifier
{
    /**
     * @param  Bar[]  $bars  the window to characterise, ascending by timestamp
     */
    public function classify(array $bars): Regime;
}
