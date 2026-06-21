<?php

namespace Tests\Support\MarketData;

use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Liquidity\DTOs\ChainLiquiditySnapshot;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityProfile;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\DTOs\StrengthBreakdown;
use App\Domain\MarketData\Liquidity\Enums\LiquidityCategory;
use App\Domain\MarketData\Liquidity\Enums\LiquidityFreshness;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\LiquidityTier;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;
use App\Domain\MarketData\Liquidity\Enums\ZoneRole;
use App\Domain\Trades\Enums\Market;
use Carbon\CarbonImmutable;

trait LiquidityFixtures
{
    protected function sampleProfile(
        string $symbol = 'NIFTY',
        int $swingLookback = 5,
        float $roundStep = 100.0,
        Market $market = Market::NSE,
        string $assetClass = 'index',
        ?array $enabledSources = null,
    ): LiquidityProfile {
        return new LiquidityProfile(
            symbol: $symbol,
            assetClass: $assetClass,
            market: $market,
            workingTimeframe: Timeframe::M5,
            enabledSources: $enabledSources ?? LiquiditySourceType::phase1Defaults(),
            strengthWeights: ['recency' => 0.20, 'touches' => 0.15, 'reaction' => 0.15, 'oiSize' => 0.25, 'proximity' => 0.15, 'confluence' => 0.10],
            roundStep: $roundStep,
            swingLookback: $swingLookback,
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
     * @param array<int, LiquiditySourceType> $contributingSources
     */
    protected function sampleZone(
        LiquiditySourceType $type = LiquiditySourceType::OiCallWall,
        float $price = 25000.0,
        float $strength = 0.8,
        ZoneDirection $direction = ZoneDirection::Above,
        LiquidityFreshness $freshness = LiquidityFreshness::Fresh,
        bool $swept = false,
        ZoneRole $role = ZoneRole::Major,
        array $contributingSources = [LiquiditySourceType::OiCallWall],
        float $freshnessScore = 0.9,
        array $metadata = [],
        ?CarbonImmutable $formedAt = null,
    ): LiquidityZone {
        return new LiquidityZone(
            id: 'zone-'.$type->value.'-'.$price,
            type: $type,
            price: $price,
            strength: $strength,
            strengthIntrinsic: 0.7,
            direction: $direction,
            source: $type->category(),
            confidence: 0.9,
            age: 5,
            freshness: $freshness,
            freshnessScore: $freshnessScore,
            formedAt: $formedAt ?? CarbonImmutable::create(2026, 6, 15, 9, 30, 0, 'Asia/Kolkata'),
            lastChangedAt: CarbonImmutable::create(2026, 6, 15, 13, 0, 0, 'Asia/Kolkata'),
            swept: $swept,
            touches: 3,
            tier: LiquidityTier::fromStrength($strength),
            role: $role,
            contributingSources: $contributingSources,
            breakdown: new StrengthBreakdown(0.8, 0.6, 0.5, 0.9, 0.4, 0.3),
            metadata: $metadata,
        );
    }

    /**
     * N flat 5-min candles around $base (high $base+5, low $base-5) — a calm series so
     * a level placed outside [base-5, base+5] is never swept, and one inside is.
     *
     * @return array<int, Candle>
     */
    protected function flatCandles(int $count, float $base = 25000.0, ?CarbonImmutable $start = null): array
    {
        $start ??= CarbonImmutable::create(2026, 6, 15, 9, 15, 0, 'Asia/Kolkata');
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            $out[] = $this->candle($start->addMinutes(5 * $i), $base, $base + 5, $base - 5, $base);
        }

        return $out;
    }

    /**
     * Two trading days of 5-min candles around 25,000. Prev day (2026-06-12) high 25,010
     * / low 24,890. Current day (2026-06-15) session high 25,060 / low 24,850, with a
     * clean swing high at 25,060 (idx 3) and swing low at 24,850 (idx 6) for lookback 2,
     * last close 24,950.
     *
     * @return array<int, Candle>
     */
    protected function twoDayCandles(): array
    {
        $out = [];

        // Previous day — only the extremes matter (high 25,010 / low 24,890).
        $d1 = CarbonImmutable::create(2026, 6, 12, 9, 15, 0, 'Asia/Kolkata');
        $out[] = $this->candle($d1, 24950, 25010, 24900, 24980);
        $out[] = $this->candle($d1->addMinutes(5), 24980, 25000, 24890, 24930);

        // Current day — [high, low, close] per bar.
        $d2 = CarbonImmutable::create(2026, 6, 15, 9, 15, 0, 'Asia/Kolkata');
        $bars = [
            [24950, 24900, 24920],
            [24980, 24930, 24960],
            [25020, 24960, 25000],
            [25060, 25010, 25040], // swing high
            [25020, 24980, 25000],
            [24980, 24930, 24950],
            [24900, 24850, 24870], // swing low
            [24950, 24880, 24920],
            [24980, 24920, 24950], // last close = current price
        ];
        foreach ($bars as $i => [$high, $low, $close]) {
            $open = $i === 0 ? $close : $bars[$i - 1][2];
            $out[] = $this->candle($d2->addMinutes(5 * $i), $open, $high, $low, $close);
        }

        return $out;
    }

    protected function candle(CarbonImmutable $ts, float $open, float $high, float $low, float $close): Candle
    {
        return new Candle(
            $ts,
            sprintf('%.2f', $open),
            sprintf('%.2f', $high),
            sprintf('%.2f', $low),
            sprintf('%.2f', $close),
            '1',
        );
    }

    protected function chainSnapshot(bool $withMigration = true): ChainLiquiditySnapshot
    {
        return new ChainLiquiditySnapshot(
            capturedAt: CarbonImmutable::create(2026, 6, 15, 14, 0, 0, 'Asia/Kolkata'),
            callWalls: [['strike' => 25000.0, 'oi' => 1_200_000], ['strike' => 25100.0, 'oi' => 800_000]],
            putWalls: [['strike' => 24800.0, 'oi' => 1_000_000]],
            migrations: $withMigration
                ? [['side' => 'CE', 'from' => 25100.0, 'to' => 25000.0, 'shift' => -100.0]]
                : [],
        );
    }
}
