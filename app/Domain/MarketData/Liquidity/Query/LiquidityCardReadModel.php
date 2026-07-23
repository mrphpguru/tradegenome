<?php

namespace App\Domain\MarketData\Liquidity\Query;

use App\Domain\MarketData\Liquidity\DTOs\Barrier;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityCardRead;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityResult;
use App\Domain\MarketData\Liquidity\Services\LiquidityEngine;

/**
 * Read model for the Market Detail page's Liquidity card.
 *
 * A thin projection over LiquidityEngine::analyze() — it runs no detector, scores nothing and
 * defines no zone of its own. Every number shown is one the engine already produced; this class
 * only chooses which of them the six reserved fields display and how they are worded.
 *
 * The engine degrades honestly (NO_PRICE_DATA / WARMUP with empty barriers), and that degradation
 * is passed straight through: a degraded result yields nulls, so the card shows placeholders
 * rather than an invented level.
 */
final class LiquidityCardReadModel
{
    public function __construct(private readonly LiquidityEngine $engine) {}

    /** @var array<string, LiquidityCardRead> request-lived memo (this read model is bound scoped) */
    private array $memo = [];

    public function for(string $symbol): LiquidityCardRead
    {
        return $this->memo[strtoupper(trim($symbol))] ??= $this->compute($symbol);
    }

    private function compute(string $symbol): LiquidityCardRead
    {
        $result = $this->engine->analyze(strtoupper(trim($symbol)));

        if (! $result->hasData()) {
            return LiquidityCardRead::empty($result->reason);
        }

        $nearest = $this->nearestBarrier($result);

        return new LiquidityCardRead(
            aboveLiquidity: $this->barrier($result->barrierAbove),
            price: number_format($result->currentPrice, 2),
            belowLiquidity: $this->barrier($result->barrierBelow),
            nearestPool: $this->barrier($nearest),
            distance: $this->distance($result, $nearest),
            strength: $this->strength($nearest),
            asOf: $result->asOf->timezone('Asia/Kolkata')->format('d M H:i'),
            hasData: true,
        );
    }

    /** "24,200 · Put wall" — the level and why the engine considers it significant. */
    private function barrier(?Barrier $barrier): ?string
    {
        if ($barrier === null || ! $barrier->hasZone()) {
            return null;
        }

        $price = number_format($barrier->zone->price, 2);
        $why = $barrier->whySignificant[0] ?? null;

        return $why !== null ? sprintf('%s · %s', $price, $why) : $price;
    }

    /** Whichever barrier price would reach first. Ties go to the one above, arbitrarily but consistently. */
    private function nearestBarrier(LiquidityResult $result): ?Barrier
    {
        $above = $result->barrierAbove->hasZone() ? $result->barrierAbove : null;
        $below = $result->barrierBelow->hasZone() ? $result->barrierBelow : null;

        if ($above === null || $below === null) {
            return $above ?? $below;
        }

        $toAbove = abs($above->zone->price - $result->currentPrice);
        $toBelow = abs($result->currentPrice - $below->zone->price);

        return $toAbove <= $toBelow ? $above : $below;
    }

    /**
     * Points to the nearest pool, plus the engine's own ATR-normalised distance where it has one —
     * the same "how far in units that mean something" idea the Evidence Card uses.
     */
    private function distance(LiquidityResult $result, ?Barrier $nearest): ?string
    {
        if ($nearest === null || ! $nearest->hasZone()) {
            return null;
        }

        $delta = $nearest->zone->price - $result->currentPrice;
        $points = sprintf('%s%s pts', $delta >= 0 ? '+' : '−', number_format(abs($delta), 2));

        return $nearest->distanceAtr !== null
            ? sprintf('%s · %s ATR', $points, number_format(abs($nearest->distanceAtr), 2))
            : $points;
    }

    /**
     * The engine's own tier and composite strength for the nearest pool, reported as it scored
     * them. The tier is the engine's word, not a judgement added here.
     */
    private function strength(?Barrier $nearest): ?string
    {
        if ($nearest === null || ! $nearest->hasZone()) {
            return null;
        }

        return sprintf('%s · %s', ucfirst($nearest->zone->tier->value ?? (string) $nearest->zone->tier), number_format($nearest->zone->strength, 2));
    }
}
