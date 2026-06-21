<?php

namespace App\Domain\MarketData\Liquidity\Detectors;

use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;

/** LE-1A Step 3 · Session Low → LiquidityZone candidate. */
final class SessionLowDetector extends AbstractPriceLiquidityDetector
{
    public function source(): LiquiditySourceType
    {
        return LiquiditySourceType::SessionLow;
    }
}
