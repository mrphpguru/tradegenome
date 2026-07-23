<?php

namespace App\Domain\MarketData\Structure\Query;

use App\Domain\MarketData\Structure\DTOs\PriceStructureRead;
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

    /** @var array<string, PriceStructureRead> request-lived memo (this read model is bound scoped) */
    private array $memo = [];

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
