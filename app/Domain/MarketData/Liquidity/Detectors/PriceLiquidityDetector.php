<?php

namespace App\Domain\MarketData\Liquidity\Detectors;

use App\Domain\MarketData\Liquidity\DTOs\LiquidityInputs;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;

/**
 * LE-1A Step 3 · the price-tier detector contract. Each detector owns ONE liquidity
 * source and maps that source's raw candidates (already in LiquidityInputs) into
 * LiquidityZone CANDIDATES — factual fields only. No scoring, confluence, freshness,
 * ranking, barriers, or map roles happen here (later steps). Pure and deterministic.
 */
interface PriceLiquidityDetector
{
    public function source(): LiquiditySourceType;

    /** @return array<int, LiquidityZone> */
    public function detect(LiquidityInputs $inputs): array;
}
