<?php

namespace App\Domain\MarketData\Structure\Query;

use App\Domain\MarketData\Context\InstrumentContextResolver;
use App\Domain\MarketData\Structure\Detection\BarNormalizer;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Structure\DTOs\BiasRead;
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

    /**
     * Timeframes that carry structure facts (§4/§10) — `m5` deliberately has none.
     *
     * This was a translation table from the chart's spelling to the fact store's. Both now use one
     * vocabulary, so it is a membership set, not a mapping: the value passes through unchanged.
     */
    private const TF_WITH_FACTS = ['m1', 'm15', 'h1', 'h4', 'd1'];

    /** Human label for the "Viewing: …" header. */
    private const TF_LABEL = ['m1' => '1 Minute', 'm5' => '5 Minute', 'm15' => '15 Minute', 'h1' => '1 Hour', 'h4' => '4 Hour', 'd1' => 'Daily'];

    /** @var array<string, PriceStructureRead> request-lived memo (this read model is bound scoped) */
    private array $memo = [];

    public function __construct(
        private readonly InstrumentContextResolver $context,
        private readonly BarNormalizer $bars,
    ) {}

    public function for(string $symbol, string $timeframe = 'm15'): PriceStructureRead
    {
        return $this->memo[strtoupper(trim($symbol)).'|'.$timeframe] ??= $this->compute($symbol, $timeframe);
    }

    private function compute(string $symbol, string $timeframe): PriceStructureRead
    {
        $symbol = strtoupper(trim($symbol));
        $label = self::TF_LABEL[$timeframe] ?? $timeframe;

        if (! StructureFact::where('symbol', $symbol)->exists()) {
            return PriceStructureRead::empty($label);
        }

        // Higher Timeframe Alignment (PD-1) — fixed d1/h4/h1, independent of the page timeframe.
        $trends = ['d1' => null, 'h4' => null, 'h1' => null, 'm15' => null];
        foreach (['d1', 'h4', 'h1'] as $tf) {
            $trends[$tf] = $this->trendFor($symbol, $tf);
        }

        // Everything else follows the page timeframe: the chart's selection mapped to the structure
        // convention. A timeframe with no facts (e.g. 5m) leaves the execution fields blank, honestly.
        $detailTf = in_array($timeframe, self::TF_WITH_FACTS, true) ? $timeframe : null;
        if ($detailTf === null) {
            return new PriceStructureRead(
                trends: $trends,
                latestSwing: null, bos: null, choch: null, trendStrength: null,
                activeFvg: null, filledFvg: null, activeOrderBlock: null, mitigatedOrderBlock: null,
                asOf: null, hasData: true,
                spot: null, nearestDemand: null, nearestSupply: null,
                bias: $this->bias($trends), currentStructure: null, timeframeLabel: $label,
            );
        }

        $bos = $this->latest($symbol, $detailTf, FactType::StructureBos);
        $choch = $this->latest($symbol, $detailTf, FactType::StructureChoch);
        $swing = $this->latestSwing($symbol, $detailTf);

        [$spot, $demand, $supply] = $this->pricePosition($symbol, $detailTf);

        return new PriceStructureRead(
            trends: $trends,
            latestSwing: $swing,
            bos: $this->describeLevel($bos),
            choch: $this->describeLevel($choch),
            trendStrength: $this->trendStrength($symbol, $detailTf),
            activeFvg: $this->openCount($symbol, $detailTf, FactType::ImbalanceFvg, [FactType::ImbalanceFill]),
            filledFvg: $this->closedCount($symbol, $detailTf, [FactType::ImbalanceFill]),
            activeOrderBlock: $this->openCount($symbol, $detailTf, FactType::OrderflowOrderBlock, [FactType::OrderflowMitigation, FactType::OrderflowInvalidation]),
            mitigatedOrderBlock: $this->closedCount($symbol, $detailTf, [FactType::OrderflowMitigation]),
            asOf: $this->asOf($symbol, $detailTf),
            hasData: true,
            spot: $spot !== null ? number_format($spot, 2) : null,
            nearestDemand: $demand,
            nearestSupply: $supply,
            bias: $this->bias($trends),
            currentStructure: $this->trendFor($symbol, $detailTf), // direction on the selected timeframe
            timeframeLabel: $label,
        );
    }

    /**
     * PD-1 · TG-PS-002 · Bias — the timeframe agreement as ONE statement ("Bullish · 3 of 4"),
     * reusing the engine's existing per-timeframe "direction of the most recent break" (already in
     * $trends via trendFor). Votes over all four timeframes (d1/h4/h1/m15), matching the Market
     * Summary card's "N of 4" reading so the page states one bias, not two. It ANNOTATES Price
     * Position — bullish leans to Demand, bearish to Supply — and never gates whether a zone shows
     * (§2/§8.2). Null only when no timeframe has a break yet.
     *
     * @param  array<string, ?string>  $trends
     */
    private function bias(array $trends): ?BiasRead
    {
        $votes = array_values(array_filter([$trends['d1'] ?? null, $trends['h4'] ?? null, $trends['h1'] ?? null]));
        if ($votes === []) {
            return null;
        }

        $bull = count(array_filter($votes, fn ($d) => $d === 'Bullish'));
        $bear = count(array_filter($votes, fn ($d) => $d === 'Bearish'));
        $total = count($votes);

        [$label, $favors, $majority] = match (true) {
            $bull > $bear => ['Bullish', 'Demand', $bull],
            $bear > $bull => ['Bearish', 'Supply', $bear],
            default => ['Mixed', null, 0],
        };

        $detail = $label === 'Mixed'
            ? sprintf('%d up · %d down of %d', $bull, $bear, $total)
            : sprintf('%d of %d timeframes', $majority, $total);

        return new BiasRead($label, $detail, $favors);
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
    private function pricePosition(string $symbol, string $detailTf): array
    {
        $picked = $this->selectNearestZones($symbol, $detailTf);
        $spot = $picked['spot'];
        if ($spot === null) {
            return [null, null, null];
        }

        $demandBest = $picked['demand'];
        $supplyBest = $picked['supply'];

        // Proximity emphasis: the nearer of the two zones to price (the side price would reach first).
        $demandCloser = $demandBest !== null && ($supplyBest === null || $demandBest['dist'] <= $supplyBest['dist']);
        $supplyCloser = $supplyBest !== null && ($demandBest === null || $supplyBest['dist'] < $demandBest['dist']);

        return [
            $spot,
            $demandBest !== null ? $this->zoneMarker($symbol, $demandBest, $demandCloser) : null,
            $supplyBest !== null ? $this->zoneMarker($symbol, $supplyBest, $supplyCloser) : null,
        ];
    }

    /** @var array<string, array{spot: ?float, demand: ?array, supply: ?array}> shared selection memo */
    private array $zoneMemo = [];

    /**
     * The nearest OPEN Demand (bullish at/below spot) + Supply (bearish at/above) on $detailTf — the
     * ONE selection the Price Structure card AND the chart overlay both consume, so the two can never
     * disagree (CHART_VISUALIZATION_SPEC §7 parity). Zones come from the selected timeframe only
     * (PD-1 Page Timeframe). "Open" reuses the engine's own lifecycle rule.
     *
     * @return array{spot: ?float, demand: ?array{zone: StructureFact, top: float, bottom: float, dist: float, side: string}, supply: ?array}
     */
    private function selectNearestZones(string $symbol, string $detailTf): array
    {
        return $this->zoneMemo[$symbol.'|'.$detailTf] ??= (function () use ($symbol, $detailTf) {
            $spot = $this->spot($symbol);
            if ($spot === null) {
                return ['spot' => null, 'demand' => null, 'supply' => null];
            }

            $closedIds = DB::table('structure_facts')
                ->where('symbol', $symbol)
                ->where('timeframe', $detailTf)
                ->whereIn('fact_type', array_map(fn (FactType $t) => $t->value, self::ZONE_CLOSE_TYPES))
                ->whereNotNull('lifecycle_of')
                ->pluck('lifecycle_of');

            $zones = StructureFact::query()
                ->where('symbol', $symbol)
                ->where('timeframe', $detailTf)
                ->whereIn('fact_type', [FactType::ImbalanceFvg->value, FactType::OrderflowOrderBlock->value])
                ->whereNotIn('fact_id', $closedIds)
                ->get(['fact_type', 'direction', 'price_ref', 'timeframe', 'formed_at_ts']);

            $demandBest = null;
            $supplyBest = null;

            foreach ($zones as $zone) {
                $top = (float) ($zone->price_ref['values']['top'] ?? 0);
                $bottom = (float) ($zone->price_ref['values']['bottom'] ?? 0);
                if ($top <= 0 || $bottom <= 0) {
                    continue;
                }
                $bullish = $zone->direction?->value === 'bullish';

                if ($bullish && $bottom <= $spot) {
                    $dist = max(0.0, $spot - $top);   // support at/below — distance down to its top edge
                    if ($demandBest === null || $dist < $demandBest['dist']) {
                        $demandBest = ['zone' => $zone, 'top' => $top, 'bottom' => $bottom, 'dist' => $dist, 'side' => 'below'];
                    }
                } elseif (! $bullish && $top >= $spot) {
                    $dist = max(0.0, $bottom - $spot); // resistance at/above — distance up to its bottom edge
                    if ($supplyBest === null || $dist < $supplyBest['dist']) {
                        $supplyBest = ['zone' => $zone, 'top' => $top, 'bottom' => $bottom, 'dist' => $dist, 'side' => 'above'];
                    }
                }
            }

            return ['spot' => $spot, 'demand' => $demandBest, 'supply' => $supplyBest];
        })();
    }

    /**
     * Raw geometry of the nearest open Demand + Supply zones for the chart overlay (Chart Visualization
     * Spec, Stage A) — the SAME pair the card names. Takes the CHART timeframe, mapped like for().
     *
     * @return array{demand: ?array{priceHigh: float, priceLow: float, timeFrom: int, type: string, direction: string}, supply: ?array}
     */
    public function nearestZoneGeometry(string $symbol, string $timeframe): array
    {
        $detailTf = in_array($timeframe, self::TF_WITH_FACTS, true) ? $timeframe : null;
        if ($detailTf === null) {
            return ['demand' => null, 'supply' => null];
        }

        $picked = $this->selectNearestZones(strtoupper(trim($symbol)), $detailTf);

        return [
            'demand' => $this->zoneGeometry($picked['demand']),
            'supply' => $this->zoneGeometry($picked['supply']),
        ];
    }

    /**
     * Raw geometry for the three Structure-section facts the card names — latest **swing**, latest
     * **BOS**, latest **CHoCH** — so the chart can draw the SAME facts (chart⇄card parity, extended
     * from the Price Position pair to the whole Structure story). Each is the single latest of its
     * kind (matching the card, which shows one each), so the chart stays calm. Null timeframe or a
     * missing fact yields null for that slot — an honest empty, never a placeholder.
     *
     * @return array{
     *   swing: array{price: float, time: int, kind: string}|null,
     *   bos: array{level: float, time: int, direction: string}|null,
     *   choch: array{level: float, time: int, direction: string}|null,
     * }
     */
    public function structureGeometry(string $symbol, string $timeframe): array
    {
        $symbol = strtoupper(trim($symbol));
        $detailTf = in_array($timeframe, self::TF_WITH_FACTS, true) ? $timeframe : null;
        if ($detailTf === null) {
            return ['swing' => null, 'bos' => null, 'choch' => null];
        }

        $swing = $this->latestSwingFact($symbol, $detailTf);

        return [
            'swing' => $swing === null ? null : [
                'price' => (float) ($swing->price_ref['values']['price'] ?? 0),
                'time' => $swing->formed_at_ts?->getTimestamp() ?? 0,
                'kind' => $swing->fact_type === FactType::SwingHigh ? 'High' : 'Low',
            ],
            'bos' => $this->breakGeometry($this->latest($symbol, $detailTf, FactType::StructureBos)),
            'choch' => $this->breakGeometry($this->latest($symbol, $detailTf, FactType::StructureChoch)),
        ];
    }

    /** @return array{level: float, time: int, direction: string}|null */
    private function breakGeometry(?StructureFact $fact): ?array
    {
        if ($fact === null) {
            return null;
        }

        return [
            'level' => (float) ($fact->price_ref['values']['price'] ?? 0),
            'time' => $fact->formed_at_ts?->getTimestamp() ?? 0,
            'direction' => $fact->direction?->value ?? 'neutral',
        ];
    }

    /** @param  array{zone: StructureFact, top: float, bottom: float}|null  $best */
    private function zoneGeometry(?array $best): ?array
    {
        if ($best === null) {
            return null;
        }

        $zone = $best['zone'];

        return [
            'priceHigh' => $best['top'],
            'priceLow' => $best['bottom'],
            'timeFrom' => $zone->formed_at_ts?->getTimestamp() ?? 0,
            'type' => $zone->fact_type->value === FactType::ImbalanceFvg->value ? 'FVG' : 'Order Block',
            'direction' => $zone->direction?->value === 'bullish' ? 'Bullish' : 'Bearish',
        ];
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

        return $this->bars->latestClose($symbol);
    }

    /**
     * @param  array{zone: StructureFact, top: float, bottom: float, dist: float, side: string}  $best
     */
    private function zoneMarker(string $symbol, array $best, bool $closer): ZonePositionMarker
    {
        $zone = $best['zone'];
        $direction = $zone->direction?->value === 'bullish' ? 'Bullish' : 'Bearish';
        $kind = $zone->fact_type->value === FactType::ImbalanceFvg->value ? 'FVG' : 'OB';

        return new ZonePositionMarker(
            type: $direction.' '.$kind,   // direction made explicit (refinement)
            range: sprintf('%s – %s', number_format($best['bottom'], 2), number_format($best['top'], 2)),
            distance: $best['dist'] < 0.5 ? 'at price' : sprintf('%s pts %s', number_format($best['dist'], 0), $best['side']),
            status: $this->zoneStatus($symbol, $zone, $best['top'], $best['bottom']),
            closer: $closer,
        );
    }

    /**
     * Fresh vs Touched for an OPEN zone (mitigated ones are already excluded). Touched = price has
     * traded into the range since the zone formed; Fresh = untested. One indexed exists() per shown
     * zone (two total), so cheap.
     *
     * Asked at the canonical m1 grain rather than the zone's own timeframe. A zone entered
     * intra-bar is entered, and the coarser series can hide that: an m15 candle whose high/low
     * straddle the zone reports a touch the m1 detail may place minutes earlier, and one that
     * merely brackets it can report a touch that never happened at all.
     */
    private function zoneStatus(string $symbol, StructureFact $zone, float $top, float $bottom): string
    {
        $touched = $this->bars->touchedSince($symbol, (string) $zone->formed_at_ts, $bottom, $top);

        return $touched ? 'Touched' : 'Fresh';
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

    private function latestSwingFact(string $symbol, string $timeframe): ?StructureFact
    {
        return StructureFact::query()
            ->where('symbol', $symbol)
            ->where('timeframe', $timeframe)
            ->whereIn('fact_type', [FactType::SwingHigh->value, FactType::SwingLow->value])
            ->orderByDesc('formed_at_ts')
            ->orderByDesc('id')
            ->first(['fact_type', 'price_ref', 'formed_at_ts']);
    }

    private function latestSwing(string $symbol, string $timeframe): ?string
    {
        $fact = $this->latestSwingFact($symbol, $timeframe);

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

    /**
     * Freshness of the underlying facts, so the card can state how current it is. `formed_at_ts`
     * mirrors the candle `ts`, which the warehouse stores as naive IST wall-clock (the last NSE m15
     * bar is 15:15, the first 09:15 — only valid read as IST). app.timezone is UTC, so it must be
     * parsed AS Asia/Kolkata; a plain parse()->timezone('Asia/Kolkata') would treat it as UTC and add
     * a spurious +5:30 (14:45 → 20:15). NOTE the option path is the opposite — captured_at is real UTC.
     */
    private function asOf(string $symbol, string $timeframe): ?string
    {
        $ts = StructureFact::query()
            ->where('symbol', $symbol)
            ->where('timeframe', $timeframe)
            ->max('formed_at_ts');

        return $ts !== null
            ? CarbonImmutable::parse($ts, 'Asia/Kolkata')->format('d M H:i')
            : null;
    }
}
