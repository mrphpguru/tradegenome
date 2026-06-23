<?php

namespace App\Domain\MarketData\Liquidity\Builders;

use App\Domain\MarketData\Liquidity\DTOs\Barrier;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityProfile;
use App\Domain\MarketData\Liquidity\DTOs\MarketContext;

/**
 * LE-1A Step 6 · describes where price sits in the liquidity field — pure geometry from
 * the two barriers, deterministic, descriptive. `balance` is 0 at the below barrier and
 * 1 at the above barrier. No predictions, no advice.
 */
final class MarketContextBuilder
{
    public function build(Barrier $above, Barrier $below, LiquidityProfile $profile): MarketContext
    {
        $a = $above->hasZone() ? abs((float) $above->distanceAtr) : null;
        $b = $below->hasZone() ? abs((float) $below->distanceAtr) : null;

        if ($a === null && $b === null) {
            return new MarketContext('In open space', 0.5);
        }
        if ($a !== null && $b === null) {
            return new MarketContext('Closer to resistance', 1.0);
        }
        if ($a === null) {
            return new MarketContext('Closer to support', 0.0);
        }

        $balance = ($a + $b) > 0 ? $b / ($a + $b) : 0.5;

        // Both barriers very close together → price is boxed inside a tight pocket.
        if (($a + $b) <= $profile->approachBandAtr) {
            return new MarketContext('Trading inside liquidity pocket', round($balance, 4));
        }

        $label = match (true) {
            $balance < 0.35 => 'Closer to support',
            $balance > 0.65 => 'Closer to resistance',
            default => 'Balanced between liquidity pools',
        };

        return new MarketContext($label, round($balance, 4));
    }
}
