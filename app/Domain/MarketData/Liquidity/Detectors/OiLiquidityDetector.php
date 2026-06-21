<?php

namespace App\Domain\MarketData\Liquidity\Detectors;

use App\Domain\MarketData\Liquidity\DTOs\LiquidityInputs;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;

/**
 * LE-1A Step 4 · the OI (derivative) detector contract. Each detector owns ONE
 * option-chain source and maps that source's candidates (already in LiquidityInputs,
 * derived upstream from a ChainLiquiditySnapshot) into LiquidityZone CANDIDATES. The
 * detectors never touch OiMigrationView — they read only what the inputs layer
 * extracted. Degrade gracefully: no chain ⇒ no OI candidates ⇒ empty result. Factual
 * fields only; no scoring, freshness, confluence, ranking, or barriers here.
 */
interface OiLiquidityDetector
{
    public function source(): LiquiditySourceType;

    /** @return array<int, LiquidityZone> */
    public function detect(LiquidityInputs $inputs): array;
}
