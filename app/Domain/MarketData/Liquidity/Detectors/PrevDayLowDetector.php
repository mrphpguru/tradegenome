<?php

namespace App\Domain\MarketData\Liquidity\Detectors;

use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;

/** LE-1A Step 3 · Previous Day Low → LiquidityZone candidate. */
final class PrevDayLowDetector extends AbstractPriceLiquidityDetector
{
    public function source(): LiquiditySourceType
    {
        return LiquiditySourceType::PrevDayLow;
    }
}
