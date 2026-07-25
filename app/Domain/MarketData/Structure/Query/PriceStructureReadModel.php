<?php

namespace App\Domain\MarketData\Structure\Query;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Context\MarketContextResolver;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Structure\DTOs\PriceStructureRead;
use App\Domain\MarketData\Structure\DTOs\ZonePositionMarker;
use App\Domain\MarketData\Structure\Enums\FactType;
use App\Domain\MarketData\Structure\Models\StructureFact;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Read model for the Market Detail page's Price Structure card.
 *
 * Read-only over facts the existing Price Structure engine already stored — it detects nothing,
 * derives no new primitive, and writes nothing. If a fact type has not been produced for a symbol,
 * the corresponding field comes back null and the card shows its placeholder; no value is invented
 * to fill a gap.
 *
 * The engine stores lifecycle as separate facts linked by `lifecycle_of` (an `imbalance.fill`
 * points at the `imbalance.fvg` it filled), so "active" is derived as "has no lifecycle fact
 * pointing at it" rather than read from a status column.
 */
final class PriceStructureReadModel
{
    /** Timeframes the card reports, in display order. */
    public const TIMEFRAMES = ['d1', 'h4', 'h1', 'm15'];

    /** The timeframe whose structure/smart-money detail the card shows. */
    private const DETAIL_TF = 'm15';

    /** Structure + Decision timeframes a Price Position zone may sit on (PD-1 §4/§5). No m1 noise. */
    private const ZONE_TIMEFRAMES = ['d1', 'h4', 'h1', 'm15'];

    /** Facts that close a zone — a zone none of these point at is "open" (PD-1 §5, engine's own rule). */
    private const ZONE_CLOSE_TYPES = [FactType::ImbalanceFill, FactType::OrderflowMitigation, FactType::OrderflowInvalidation];

    /** @var array<string, PriceStructureRead> request-lived memo (this read model is bound scoped) */
    private array $memo = [];

    public function __construct(private readonly MarketContextResolver $context) {}

    public function for(string $symbol): PriceStructureRead
    {
        return $this->memo[strtoupper(trim($symbol))] ??= $this->compute($symbol);
    }

    private function compute(string $symbol): PriceStructureRead
    {
        $symbol = strtoupper(trim($symbol));

        if (! StructureFact::where('symbol', $symbol)->exists()) {
            return PriceStructureRead::empty();
        }

        $trends = [];
        foreach (self::TIMEFRAMES as $tf) {
            $trends[$tf] = $this->trendFor($symbol, $tf);
        }

        $bos = $this->latest($symbol, self::DETAIL_TF, FactType::StructureBos);
        $choch = $this->latest($symbol, self::DETAIL_TF, FactType::StructureChoch);
        $swing = $this->latestSwing($symbol, self::DETAIL_TF);

        [$spot, $demand, $supply] = $this->pricePosition($symbol);

        return new PriceStructureRead(
            trends: $trends,
            latestSwing: $swing,
            bos: $this->describeLevel($bos),
            choch: $this->describeLevel($choch),
            trendStrength: $this->trendStrength($symbol, self::DETAIL_TF),
            activeFvg: $this->openCount($symbol, self::DETAIL_TF, FactType::ImbalanceFvg, [FactType::ImbalanceFill]),
            filledFvg: $this->closedCount($symbol, self::DETAIL_TF, [FactType::ImbalanceFill]),
            activeOrderBlock: $this->openCount($symbol, self::DETAIL_TF, FactType::OrderflowOrderBlock, [FactType::OrderflowMitigation, FactType::OrderflowInvalidation]),
            mitigatedOrderBlock: $this->closedCount($symbol, self::DETAIL_TF, [FactType::OrderflowMitigation]),
            asOf: $this->asOf($symbol, self::DETAIL_TF),
            hasData: true,
            spot: $spot !== null ? number_format($spot, 2) : null,
            nearestDemand: $demand,
            nearestSupply: $supply,
        );
    }

    /**
     * PD-1 · TG-PS-001 · Price Position — the UNCONDITIONAL answer. Finds the nearest OPEN Demand
     * (bullish zone at/below spot — support) and nearest OPEN Supply (bearish zone at/above spot —
     * resistance) across the Structure/Decision timeframes. "Open" reuses the engine's own lifecycle
     * rule (no fill/mitigation/invalidation fact points at the zone). It waits on nothing — no bias,
     * no structure event, no playbook. Returns [spot, demand, supply]; any element may be null.
     *
     * @return array{0: ?float, 1: ?ZonePositionMarker, 2: ?ZonePositionMarker}
     */
    private function pricePosition(string $symbol): array
    {
        $spot = $this->spot($symbol);
        if ($spot === null) {
            return [null, null, null];
        }

        $closedIds = DB::table('structure_facts')
            ->where('symbol', $symbol)
            ->whereIn('timeframe', self::ZONE_TIMEFRAMES)
            ->whereIn('fact_type', array_map(fn (FactType $t) => $t->value, self::ZONE_CLOSE_TYPES))
            ->whereNotNull('lifecycle_of')
            ->pluck('lifecycle_of');

        $zones = StructureFact::query()
            ->where('symbol', $symbol)
            ->whereIn('timeframe', self::ZONE_TIMEFRAMES)
            ->whereIn('fact_type', [FactType::ImbalanceFvg->value, FactType::OrderflowOrderBlock->value])
            ->whereNotIn('fact_id', $closedIds)
            ->get(['fact_type', 'direction', 'price_ref']);

        $demand = null;
        $demandDist = INF;
        $supply = null;
        $supplyDist = INF;

        foreach ($zones as $zone) {
            $top = (float) ($zone->price_ref['values']['top'] ?? 0);
            $bottom = (float) ($zone->price_ref['values']['bottom'] ?? 0);
            if ($top <= 0 || $bottom <= 0) {
                continue;
            }
            $bullish = $zone->direction?->value === 'bullish';

            if ($bullish && $bottom <= $spot) {
                // Demand — support at/below price. Distance from spot down to the zone's top edge.
                $dist = max(0.0, $spot - $top);
                if ($dist < $demandDist) {
                    $demandDist = $dist;
                    $demand = $this->zoneMarker($zone, $top, $bottom, $dist, 'below');
                }
            } elseif (! $bullish && $top >= $spot) {
                // Supply — resistance at/above price. Distance from spot up to the zone's bottom edge.
                $dist = max(0.0, $bottom - $spot);
                if ($dist < $supplyDist) {
                    $supplyDist = $dist;
                    $supply = $this->zoneMarker($zone, $top, $bottom, $dist, 'above');
                }
            }
        }

        return [$spot, $demand, $supply];
    }

    /**
     * Current price the zones are measured against. Option A (PD-1 review, 2026-07-25): the page's
     * canonical price — the same pinned capture's `future_ref` the header reads — so the card and
     * header never show two different prices. Falls back to the latest candle close for an
     * instrument with no chain capture.
     */
    private function spot(string $symbol): ?float
    {
        $ctx = $this->context->resolve($symbol);
        if ($ctx?->captureId !== null) {
            $ref = OptionChainCapture::query()->whereKey($ctx->captureId)->value('future_ref');
            if ($ref !== null) {
                return (float) $ref;
            }
        }

        $close = MarketCandle::query()->where('instrument', $symbol)->orderByDesc('ts')->value('close');

        return $close !== null ? (float) $close : null;
    }

    private function zoneMarker(StructureFact $zone, float $top, float $bottom, float $distance, string $side): ZonePositionMarker
    {
        return new ZonePositionMarker(
            type: $zone->fact_type->value === FactType::ImbalanceFvg->value ? 'FVG' : 'Order Block',
            range: sprintf('%s – %s', number_format($bottom, 2), number_format($top, 2)),
            distance: $distance < 0.5 ? 'at price' : sprintf('%s pts %s', number_format($distance, 0), $side),
        );
    }

    /**
     * Market structure on a timeframe is the direction of its most recent break — the standard SMC
     * reading. A CHoCH that post-dates the last BOS wins, because a change of character is by
     * definition the newer statement about direction.
     */
    private function trendFor(string $symbol, string $timeframe): ?string
    {
        $fact = StructureFact::query()
            ->where('symbol', $symbol)
            ->where('timeframe', $timeframe)
            ->whereIn('fact_type', [FactType::StructureBos->value, FactType::StructureChoch->value])
            ->orderByDesc('formed_at_ts')
            ->orderByDesc('id')
            ->first(['fact_type', 'direction']);

        return match ($fact?->direction?->value) {
            'bullish' => 'Bullish',
            'bearish' => 'Bearish',
            default => null,
        };
    }

    private function latest(string $symbol, string $timeframe, FactType $type): ?StructureFact
    {
        return StructureFact::query()
            ->where('symbol', $symbol)
            ->where('timeframe', $timeframe)
            ->where('fact_type', $type->value)
            ->orderByDesc('formed_at_ts')
            ->orderByDesc('id')
            ->first();
    }

    private function latestSwing(string $symbol, string $timeframe): ?string
    {
        $fact = StructureFact::query()
            ->where('symbol', $symbol)
            ->where('timeframe', $timeframe)
            ->whereIn('fact_type', [FactType::SwingHigh->value, FactType::SwingLow->value])
            ->orderByDesc('formed_at_ts')
            ->orderByDesc('id')
            ->first(['fact_type', 'price_ref', 'formed_at_ts']);

        if ($fact === null) {
            return null;
        }

        $kind = $fact->fact_type === FactType::SwingHigh ? 'High' : 'Low';
        $price = $fact->price_ref['values']['price'] ?? null;

        return $price !== null
            ? sprintf('%s %s', $kind, number_format((float) $price, 2))
            : $kind;
    }

    /** "Bullish 24,090.05" — the direction and the level it broke, never an interpretation. */
    private function describeLevel(?StructureFact $fact): ?string
    {
        if ($fact === null) {
            return null;
        }

        $direction = ucfirst($fact->direction?->value ?? '');
        $price = $fact->price_ref['values']['price'] ?? null;

        if ($price === null) {
            return $direction ?: null;
        }

        return trim(sprintf('%s %s', $direction, number_format((float) $price, 2)));
    }

    /**
     * How many consecutive breaks agree with the current direction — a count, not a score. Three
     * bullish breaks in a row reads "3 consecutive bullish"; the trader decides what that is worth.
     */
    private function trendStrength(string $symbol, string $timeframe): ?string
    {
        $recent = StructureFact::query()
            ->where('symbol', $symbol)
            ->where('timeframe', $timeframe)
            ->whereIn('fact_type', [FactType::StructureBos->value, FactType::StructureChoch->value])
            ->orderByDesc('formed_at_ts')
            ->orderByDesc('id')
            ->limit(10)
            ->pluck('direction');

        if ($recent->isEmpty()) {
            return null;
        }

        $current = $recent->first()?->value;
        if ($current === null) {
            return null;
        }

        $run = 0;
        foreach ($recent as $direction) {
            if ($direction?->value !== $current) {
                break;
            }
            $run++;
        }

        return sprintf('%d consecutive %s', $run, $current);
    }

    /**
     * Facts of $type that no lifecycle fact closes. `lifecycle_of` carries the fact_id of the fact
     * being closed, so "open" is "not referenced by any closing fact".
     *
     * @param  list<FactType>  $closedBy
     */
    private function openCount(string $symbol, string $timeframe, FactType $type, array $closedBy): int
    {
        $closed = DB::table('structure_facts')
            ->where('symbol', $symbol)
            ->where('timeframe', $timeframe)
            ->whereIn('fact_type', array_map(fn (FactType $t) => $t->value, $closedBy))
            ->whereNotNull('lifecycle_of')
            ->select('lifecycle_of');

        return StructureFact::query()
            ->where('symbol', $symbol)
            ->where('timeframe', $timeframe)
            ->where('fact_type', $type->value)
            ->whereNotIn('fact_id', $closed)
            ->count();
    }

    /** @param  list<FactType>  $types */
    private function closedCount(string $symbol, string $timeframe, array $types): int
    {
        return StructureFact::query()
            ->where('symbol', $symbol)
            ->where('timeframe', $timeframe)
            ->whereIn('fact_type', array_map(fn (FactType $t) => $t->value, $types))
            ->count();
    }

    /** Freshness of the underlying facts, so the card can state how current it is. */
    private function asOf(string $symbol, string $timeframe): ?string
    {
        $ts = StructureFact::query()
            ->where('symbol', $symbol)
            ->where('timeframe', $timeframe)
            ->max('formed_at_ts');

        return $ts !== null
            ? CarbonImmutable::parse($ts)->timezone('Asia/Kolkata')->format('d M H:i')
            : null;
    }
}
