<?php

namespace App\Domain\MarketData\Liquidity\Detectors;

use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;

/** LE-1A Step 3 · Swing High pivots → LiquidityZone candidates (one per pivot). */
final class SwingHighDetector extends AbstractPriceLiquidityDetector
{
    public function source(): LiquiditySourceType
    {
        return LiquiditySourceType::SwingHigh;
    }
}
