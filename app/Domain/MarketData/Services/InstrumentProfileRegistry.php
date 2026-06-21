<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\InstrumentProfile;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\Trades\Enums\Market;

/**
 * MSE-1A · maps a symbol to its calibration profile. Two asset-class templates
 * (index, commodity future) cover the four target instruments; an unconfigured
 * symbol degrades to the index template rather than failing, so the engine always
 * has thresholds to work with. Thresholds are provisional until tuned against real
 * candles (MSE-1c) — they are data here, not code, so tuning needs no refactor.
 */
final class InstrumentProfileRegistry
{
    /** Known commodity-future underlyings (normalized). Everything else → index template. */
    private const COMMODITIES = ['NATURALGAS', 'CRUDEOIL', 'GOLD', 'SILVER', 'COPPER'];

    /** Indices that trade on BSE (their index instrument lives under the BSE exchange). */
    private const BSE_INDICES = ['SENSEX', 'BANKEX'];

    /** Explicitly recognised symbols (for has()). */
    private const KNOWN = ['NIFTY', 'BANKNIFTY', 'FINNIFTY', 'SENSEX', 'NATURALGAS', 'CRUDEOIL'];

    public function for(string $symbol): InstrumentProfile
    {
        $normalized = $this->normalize($symbol);

        if (in_array($normalized, self::COMMODITIES, true)) {
            return $this->commodityFut($normalized);
        }

        return $this->index($normalized, in_array($normalized, self::BSE_INDICES, true) ? Market::BSE : Market::NSE);
    }

    public function has(string $symbol): bool
    {
        return in_array($this->normalize($symbol), self::KNOWN, true);
    }

    private function normalize(string $symbol): string
    {
        return strtoupper(str_replace(' ', '', trim($symbol)));
    }

    /** Low-ATR index template (NIFTY/BANKNIFTY on NSE, SENSEX/BANKEX on BSE). */
    private function index(string $symbol, Market $market = Market::NSE): InstrumentProfile
    {
        return new InstrumentProfile(
            symbol: $symbol,
            assetClass: 'index',
            market: $market,
            workingTimeframe: Timeframe::M5,
            atrPeriod: 14,
            atrPctileLookback: 60,
            trendLookback: 20,
            trendMoveAtr: 1.5,
            rangeContainMin: 0.60,
            squeezePctileMax: 0.20,
            minInsideBars: 3,
            warmupBars: 20,
            staleAfterMinutes: 15,
            dwellBars: 2,
            switchMargin: 0.05,
            trendingWeights: ['move' => 0.5, 'efficiency' => 0.5],
            rangeWeights: ['containment' => 0.35, 'noProgress' => 0.30, 'touches' => 0.20, 'inefficiency' => 0.15],
            expansionWeights: ['vol' => 0.4, 'rising' => 0.3, 'expanding' => 0.3],
            compressionWeights: ['squeeze' => 0.4, 'lowVol' => 0.3, 'insideBars' => 0.3],
        );
    }

    /** High-ATR, news-driven MCX commodity-future template (Natural Gas, Crude). */
    private function commodityFut(string $symbol): InstrumentProfile
    {
        return new InstrumentProfile(
            symbol: $symbol,
            assetClass: 'commodity_fut',
            market: Market::MCX,
            workingTimeframe: Timeframe::M5,
            atrPeriod: 14,
            atrPctileLookback: 60,
            trendLookback: 20,
            trendMoveAtr: 2.0,        // commodities need a bigger move to call a trend
            rangeContainMin: 0.60,
            squeezePctileMax: 0.20,
            minInsideBars: 3,
            warmupBars: 20,
            staleAfterMinutes: 15,
            dwellBars: 2,
            switchMargin: 0.05,
            trendingWeights: ['move' => 0.5, 'efficiency' => 0.5],
            rangeWeights: ['containment' => 0.35, 'noProgress' => 0.30, 'touches' => 0.20, 'inefficiency' => 0.15],
            expansionWeights: ['vol' => 0.4, 'rising' => 0.3, 'expanding' => 0.3],
            compressionWeights: ['squeeze' => 0.4, 'lowVol' => 0.3, 'insideBars' => 0.3],
        );
    }
}
