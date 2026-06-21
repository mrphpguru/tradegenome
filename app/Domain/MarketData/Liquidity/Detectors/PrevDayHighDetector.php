<?php

namespace App\Domain\MarketData\Liquidity\Detectors;

use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;

/** LE-1A Step 3 · Previous Day High → LiquidityZone candidate. */
final class PrevDayHighDetector extends AbstractPriceLiquidityDetector
{
    public function source(): LiquiditySourceType
    {
        return LiquiditySourceType::PrevDayHigh;
    }
}
