<?php

namespace App\Domain\MarketData\Liquidity\Services;

use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityProfile;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\Trades\Enums\Market;

/**
 * LE-1A · maps a symbol to its LiquidityProfile (the LE analogue of MSE's
 * InstrumentProfileRegistry). Two asset-class templates — index and commodity future —
 * cover the four target instruments; an unconfigured symbol degrades to the index
 * template. Thresholds/weights are data (provisional, tuned later), not code.
 */
final class LiquidityProfileRegistry
{
    private const COMMODITIES = ['NATURALGAS', 'CRUDEOIL', 'GOLD', 'SILVER', 'COPPER'];

    /** Indices that trade on BSE (their index instrument lives under the BSE exchange). */
    private const BSE_INDICES = ['SENSEX', 'BANKEX'];

    public function for(string $symbol): LiquidityProfile
    {
        $normalized = strtoupper(str_replace(' ', '', trim($symbol)));

        if (in_array($normalized, self::COMMODITIES, true)) {
            return $this->commodityFut($normalized);
        }

        return $this->index($normalized, in_array($normalized, self::BSE_INDICES, true) ? Market::BSE : Market::NSE);
    }

    private function index(string $symbol, Market $market = Market::NSE): LiquidityProfile
    {
        return new LiquidityProfile(
            symbol: $symbol,
            assetClass: 'index',
            market: $market,
            workingTimeframe: Timeframe::M5,
            enabledSources: LiquiditySourceType::phase1Defaults(),
            strengthWeights: $this->defaultWeights(),
            roundStep: 50.0,
            swingLookback: 5,
            mergeToleranceAtr: 0.25,
            equalLevelToleranceAtr: 0.15,
            barrierFloor: 0.4,
            testBandAtr: 0.25,
            approachBandAtr: 1.0,
            vacuumBandAtr: 2.0,
            freshnessHalfLife: ['price' => 120.0, 'oi' => 24.0],
            consumedFloor: 0.1,
            freshnessMultiplier: ['freshMax' => 1.2, 'agingMin' => 0.6, 'consumed' => 0.1],
            warmupBars: 20,
            staleAfterMinutes: 15,
        );
    }

    private function commodityFut(string $symbol): LiquidityProfile
    {
        return new LiquidityProfile(
            symbol: $symbol,
            assetClass: 'commodity_fut',
            market: Market::MCX,
            workingTimeframe: Timeframe::M5,
            enabledSources: LiquiditySourceType::phase1Defaults(),
            strengthWeights: $this->defaultWeights(),
            roundStep: 10.0,
            swingLookback: 5,
            mergeToleranceAtr: 0.25,
            equalLevelToleranceAtr: 0.15,
            barrierFloor: 0.4,
            testBandAtr: 0.25,
            approachBandAtr: 1.0,
            vacuumBandAtr: 2.0,
            freshnessHalfLife: ['price' => 120.0, 'oi' => 24.0],
            consumedFloor: 0.1,
            freshnessMultiplier: ['freshMax' => 1.2, 'agingMin' => 0.6, 'consumed' => 0.1],
            warmupBars: 20,
            staleAfterMinutes: 15,
        );
    }

    /**
     * Strength-factor weights (renormalised per applicable set). OI size carries real
     * weight so a large institutional wall stays visible (LE-1B Problem 4); confluence
     * rewards stacked levels.
     *
     * @return array<string, float>
     */
    private function defaultWeights(): array
    {
        return ['recency' => 0.20, 'touches' => 0.15, 'reaction' => 0.15, 'oiSize' => 0.25, 'proximity' => 0.15, 'confluence' => 0.10];
    }
}
