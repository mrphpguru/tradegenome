<?php

namespace App\Domain\MarketData\Liquidity\Services;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\MarketInstrument;
use App\Domain\MarketData\Liquidity\Builders\BarrierBuilder;
use App\Domain\MarketData\Liquidity\Builders\LiquidityEventBuilder;
use App\Domain\MarketData\Liquidity\Builders\LiquidityMapBuilder;
use App\Domain\MarketData\Liquidity\Builders\MarketContextBuilder;
use App\Domain\MarketData\Liquidity\Contracts\ChainSnapshotProvider;
use App\Domain\MarketData\Liquidity\DTOs\ChainLiquiditySnapshot;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityProfile;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityResult;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use Carbon\CarbonImmutable;

/**
 * LE-1A Step 7 · the orchestrator. Pure composition of the existing LE components — it
 * introduces NO new scoring, freshness, barrier, event, or context logic; it only wires
 * the pipeline:
 *
 *   inputs → price detectors → OI detectors → freshness → scoring → barriers → map →
 *   context → event → LiquidityResult
 *
 * Derive-on-read. Degrades honestly: missing candles → NO_PRICE_DATA (empty
 * barriers/map); no chain → price-only (OI detectors yield nothing); no liquidity →
 * empty structures with a Vacuum event. Deterministic.
 *
 * @param array<int, \App\Domain\MarketData\Liquidity\Detectors\PriceLiquidityDetector> $priceDetectors
 * @param array<int, \App\Domain\MarketData\Liquidity\Detectors\OiLiquidityDetector>    $oiDetectors
 */
final class LiquidityEngine
{
    public function __construct(
        private readonly MarketDataProvider $provider,
        private readonly LiquidityProfileRegistry $registry,
        private readonly ChainSnapshotProvider $chains,
        private readonly LiquidityInputsBuilder $inputsBuilder,
        private readonly array $priceDetectors,
        private readonly array $oiDetectors,
        private readonly LiquidityConfluenceMerger $merger,
        private readonly LiquidityFreshnessCalculator $freshness,
        private readonly LiquidityScorer $scorer,
        private readonly BarrierBuilder $barriers,
        private readonly LiquidityMapBuilder $map,
        private readonly MarketContextBuilder $context,
        private readonly LiquidityEventBuilder $events,
    ) {}

    /** Instrument entry: resolve profile, fetch candles + chain, then orchestrate. */
    public function analyze(string $instrument, ?CarbonImmutable $asOf = null): LiquidityResult
    {
        $asOf ??= CarbonImmutable::now();
        $profile = $this->registry->for($instrument);

        $candles = $this->provider->getCandles(
            new MarketInstrument($profile->symbol, $profile->market),
            $asOf->subDays(30),
            $asOf,
            $profile->workingTimeframe,
        );

        return $this->analyzeFromInputs($candles, $this->chains->forInstrument($instrument, $asOf), $profile, $asOf);
    }

    /**
     * The pure orchestration core — drive directly from fixtures (no provider, no chain
     * source). Deterministic.
     *
     * @param array<int, Candle> $candles
     */
    public function analyzeFromInputs(array $candles, ?ChainLiquiditySnapshot $chain, LiquidityProfile $profile, CarbonImmutable $asOf): LiquidityResult
    {
        $candles = $this->sortedUpTo($candles, $asOf);

        if ($candles === []) {
            return LiquidityResult::degraded($profile->symbol, $asOf, $profile->workingTimeframe, 'NO_PRICE_DATA');
        }

        $inputs = $this->inputsBuilder->build($candles, $chain, $profile, $asOf);

        // Detect all raw zones, merge confluent levels, then enrich (freshness → scoring).
        $raw = [];
        foreach ([...$this->priceDetectors, ...$this->oiDetectors] as $detector) {
            foreach ($detector->detect($inputs) as $zone) {
                $raw[] = $zone;
            }
        }
        $raw = $this->merger->merge($raw, $inputs->currentPrice, $inputs->atr, $profile);

        $zones = [];
        foreach ($raw as $zone) {
            $assessed = $this->freshness->assess($zone, $candles, $profile, $asOf);
            $zones[] = $this->scorer->score($assessed, $candles, $inputs->currentPrice, $inputs->atr, $profile);
        }

        // Build the trader-facing structures from the scored zones.
        $barriers = $this->barriers->build($zones, $inputs->currentPrice, $inputs->atr, $profile);
        $map = $this->map->build($zones, $inputs->currentPrice);
        $context = $this->context->build($barriers['above'], $barriers['below'], $profile);
        $event = $this->events->build($zones, $inputs->currentPrice, $inputs->atr, $profile);

        return new LiquidityResult(
            instrument: $profile->symbol,
            asOf: $asOf,
            timeframe: $profile->workingTimeframe,
            currentPrice: $inputs->currentPrice,
            zones: $zones,
            barrierAbove: $barriers['above'],
            barrierBelow: $barriers['below'],
            nextEvent: $event,
            marketContext: $context,
            map: $map,
            reason: null,
            engineVersion: LiquidityResult::VERSION,
        );
    }

    /**
     * @param array<int, Candle> $candles
     * @return array<int, Candle>
     */
    private function sortedUpTo(array $candles, CarbonImmutable $asOf): array
    {
        $candles = array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->lte($asOf)));
        usort($candles, static fn (Candle $a, Candle $b) => $a->timestamp <=> $b->timestamp);

        return $candles;
    }
}
