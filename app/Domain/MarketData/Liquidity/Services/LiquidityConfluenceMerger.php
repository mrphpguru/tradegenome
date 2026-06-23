<?php

namespace App\Domain\MarketData\Liquidity\Services;

use App\Domain\MarketData\Liquidity\DTOs\LiquidityProfile;
use App\Domain\MarketData\Liquidity\DTOs\LiquidityZone;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use App\Domain\MarketData\Liquidity\Enums\ZoneDirection;

/**
 * LE-1B · merges coincident raw zones (within an ATR-fraction price tolerance) into one
 * LiquidityZone, so the map and barriers show a single confluence level instead of
 * stacked duplicates (e.g. "23,902 Session Low + Swing Low"). Runs after detection,
 * before scoring: the merged zone's `contributingSources` is the union of the members'
 * sources, which the scorer turns into a confluence strength bump — explainability
 * (the source list) is preserved.
 *
 * Deterministic: zones are price-sorted, then greedily grouped within `mergeToleranceAtr
 * × atr`. The representative price/type is the highest-priority member (OI walls and
 * named price levels anchor over swings/round numbers); `formedAt` is the freshest
 * member so a confluence including a fresh level stays fresh; OI size is the max across
 * members so a big wall's OI is never diluted.
 */
final class LiquidityConfluenceMerger
{
    /** @param array<int, LiquidityZone> $zones */
    public function merge(array $zones, float $currentPrice, float $atr, LiquidityProfile $profile): array
    {
        if (count($zones) < 2) {
            return $zones;
        }

        $atr = $atr > 0 ? $atr : 1.0;
        $tolerance = $atr * $profile->mergeToleranceAtr;

        usort($zones, static fn (LiquidityZone $a, LiquidityZone $b) => $a->price <=> $b->price);

        $merged = [];
        $group = [$zones[0]];
        $anchorPrice = $zones[0]->price;

        foreach (array_slice($zones, 1) as $zone) {
            // Join only if within tolerance of the group ANCHOR (so a dense chain can't drift
            // into one wide zone) AND on the same side of price (above/below liquidity never
            // merge — a resistance level must not absorb a support level).
            $sameSide = ($zone->price >= $currentPrice) === ($anchorPrice >= $currentPrice);
            if ($sameSide && abs($zone->price - $anchorPrice) <= $tolerance) {
                $group[] = $zone;
            } else {
                $merged[] = $this->fuse($group, $currentPrice);
                $group = [$zone];
                $anchorPrice = $zone->price;
            }
        }
        $merged[] = $this->fuse($group, $currentPrice);

        return $merged;
    }

    /** @param array<int, LiquidityZone> $group */
    private function fuse(array $group, float $currentPrice): LiquidityZone
    {
        if (count($group) === 1) {
            return $group[0];
        }

        // Anchor = the highest-priority member (lowest rank); tie-break the lowest price.
        usort($group, fn (LiquidityZone $a, LiquidityZone $b) => [$this->rank($a->type), $a->price] <=> [$this->rank($b->type), $b->price]);
        $anchor = $group[0];

        $sources = [];
        $oi = null;
        $metadata = $anchor->metadata;
        $formedAt = null;
        foreach ($group as $z) {
            foreach ($z->contributingSources as $s) {
                if (! in_array($s, $sources, true)) {
                    $sources[] = $s;
                }
            }
            if (isset($z->metadata['oi'])) {
                $oi = max($oi ?? 0, (int) $z->metadata['oi']);
            }
            if ($z->formedAt !== null && ($formedAt === null || $z->formedAt->gt($formedAt))) {
                $formedAt = $z->formedAt;
            }
        }
        if ($oi !== null) {
            $metadata['oi'] = $oi;
        }

        return $anchor->with(
            direction: ZoneDirection::relative($anchor->price, $currentPrice),
            formedAt: $formedAt ?? $anchor->formedAt,
            lastChangedAt: $formedAt ?? $anchor->lastChangedAt,
            contributingSources: $sources,
            metadata: $metadata,
        );
    }

    /** Lower = higher priority when picking the representative of a confluence. */
    private function rank(LiquiditySourceType $type): int
    {
        return match ($type) {
            LiquiditySourceType::OiCallWall, LiquiditySourceType::OiPutWall, LiquiditySourceType::OiMigrationZone => 0,
            LiquiditySourceType::PrevDayHigh, LiquiditySourceType::PrevDayLow,
            LiquiditySourceType::WeeklyHigh, LiquiditySourceType::WeeklyLow,
            LiquiditySourceType::SessionHigh, LiquiditySourceType::SessionLow => 1,
            LiquiditySourceType::SwingHigh, LiquiditySourceType::SwingLow => 2,
            LiquiditySourceType::EqualHighs, LiquiditySourceType::EqualLows => 3,
            LiquiditySourceType::GapArea => 4,
            LiquiditySourceType::RoundNumber => 5,
        };
    }
}
