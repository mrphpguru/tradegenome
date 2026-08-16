<?php

namespace App\Domain\MarketData\OptionStructure\Query;

use App\Domain\MarketData\Context\InstrumentContextResolver;
use App\Domain\MarketData\Greeks\OptionGreeksCalculator;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\OptionStructure\DTOs\OptionStructureRead;
use App\Domain\MarketData\OptionStructure\DTOs\OptionWallLevels;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Read model for the Market Detail page's Option Structure card.
 *
 * Reuses what already exists and computes no new market primitive:
 *  - option.* facts already stored by the Option Structure engine (max pain, PCR, walls,
 *    wall migration) — read, never recalculated;
 *  - OptionGreeksCalculator (Black-76 + IV solver) for ATM IV, which the engine does not store;
 *  - the latest ok capture for the ATM strike.
 *
 * Fields the project genuinely does not compute return null and the card shows "--". Dealer Bias
 * is the notable one: it means dealer gamma positioning, and nothing here models that. Mapping the
 * archetype label onto it would be fabrication by relabelling, so it stays empty.
 */
final class OptionStructureReadModel
{
    public function __construct(
        private readonly OptionGreeksCalculator $greeks,
        private readonly InstrumentContextResolver $context,
    ) {}

    /** @var array<string, OptionStructureRead> request-lived memo (this read model is bound scoped) */
    private array $memo = [];

    public function for(string $symbol, ?string $expiry = null): OptionStructureRead
    {
        return $this->memo[strtoupper(trim($symbol)).'|'.($expiry ?? '')] ??= $this->compute($symbol, $expiry);
    }

    /** @var array<string, OptionWallLevels> request-lived memo for the raw wall levels */
    private array $wallMemo = [];

    /**
     * The raw numeric wall levels for the chart's Option Walls overlay. Reads the SAME
     * context-scoped facts as {@see for()} (same InstrumentContextResolver, same `latestFacts()` query),
     * so the overlay's lines and the card's strings can never describe different contracts. Returns
     * an empty value object when the context is unresolved or no wall facts exist.
     */
    public function walls(string $symbol, ?string $expiry = null): OptionWallLevels
    {
        return $this->wallMemo[strtoupper(trim($symbol)).'|'.($expiry ?? '')] ??= $this->computeWalls($symbol, $expiry);
    }

    private function computeWalls(string $symbol, ?string $expiry): OptionWallLevels
    {
        $ctx = $this->context->resolve($symbol, $expiry);
        if ($ctx === null) {
            return OptionWallLevels::empty();
        }

        $facts = $this->latestFacts($ctx->instrument, $ctx->expiry);
        $call = $facts['option.call_wall'] ?? null;
        $put = $facts['option.put_wall'] ?? null;
        $maxPain = $facts['option.max_pain'] ?? null;

        return new OptionWallLevels(
            callWallPrice: $call['price'] ?? null,
            callWallOi: isset($call['attributes']['oi']) ? (int) $call['attributes']['oi'] : null,
            callWallIntent: $call['attributes']['intent'] ?? null,
            putWallPrice: $put['price'] ?? null,
            putWallOi: isset($put['attributes']['oi']) ? (int) $put['attributes']['oi'] : null,
            putWallIntent: $put['attributes']['intent'] ?? null,
            maxPainPrice: $maxPain['price'] ?? null,
        );
    }

    private function compute(string $symbol, ?string $expiry): OptionStructureRead
    {
        $ctx = $this->context->resolve($symbol, $expiry);
        if ($ctx === null) {
            return OptionStructureRead::empty();
        }
        $symbol = $ctx->instrument;

        // The atm/IV (from the capture) and the walls/max-pain/PCR (from option_structure_facts.series)
        // describe the same contract as every other card: the capture is the exact row the context
        // pinned, and the facts are scoped to the context expiry. Neither is chosen here.
        $capture = $ctx->captureId !== null
            ? OptionChainCapture::with('strikes')->whereKey($ctx->captureId)->first()
            : null;

        $facts = $this->latestFacts($symbol, $ctx->expiry);

        if ($capture === null && $facts === []) {
            return OptionStructureRead::empty();
        }

        $callWall = $facts['option.call_wall'] ?? null;
        $putWall = $facts['option.put_wall'] ?? null;

        return new OptionStructureRead(
            atmStrike: $capture?->atm_strike !== null ? $this->num((float) $capture->atm_strike) : null,
            maxPain: $this->maxPain($facts['option.max_pain'] ?? null),
            pcr: isset($facts['option.pcr']['attributes']['pcr'])
                ? number_format((float) $facts['option.pcr']['attributes']['pcr'], 2)
                : null,
            atmIv: $this->atmIv($capture),
            ivRank: $this->ivRank($symbol),
            callWall: $this->wall($callWall),
            putWall: $this->wall($putWall),
            defenders: $this->defenders($callWall, $putWall),
            oiMigration: $this->migration($facts['option.wall_migration'] ?? null),
            dealerBias: null,
            expiry: CarbonImmutable::parse($ctx->expiry)->format('d M'),
            asOf: $this->asOf($facts, $capture),
            hasData: true,
        );
    }

    /**
     * Latest fact of each type for the underlying. One query, then reduced in PHP — the fact store
     * carries tens of thousands of rows per underlying and a per-type subquery would scan it once
     * per field.
     *
     * @return array<string, array{price: ?float, attributes: array, formed_at_ts: string}>
     */
    private function latestFacts(string $symbol, string $expiry): array
    {
        $types = ['option.max_pain', 'option.pcr', 'option.call_wall', 'option.put_wall', 'option.wall_migration'];

        // series = the expiry the fact was formed for. Scoping to the context expiry stops the card
        // pulling the newest fact of a DIFFERENT (e.g. already-expired) contract.
        $rows = DB::table('option_structure_facts')
            ->where('underlying', $symbol)
            ->where('series', $expiry)
            ->whereIn('fact_type', $types)
            ->orderByDesc('formed_at_ts')
            ->limit(200)
            ->get(['fact_type', 'price_ref', 'attributes', 'formed_at_ts']);

        $out = [];
        foreach ($rows as $row) {
            if (isset($out[$row->fact_type])) {
                continue;   // rows are newest-first, so the first hit wins
            }

            $priceRef = json_decode((string) $row->price_ref, true);

            $out[$row->fact_type] = [
                'price' => isset($priceRef['values']['price']) ? (float) $priceRef['values']['price'] : null,
                'attributes' => json_decode((string) $row->attributes, true) ?: [],
                'formed_at_ts' => $row->formed_at_ts,
            ];
        }

        return $out;
    }

    private function maxPain(?array $fact): ?string
    {
        if ($fact === null || $fact['price'] === null) {
            return null;
        }

        $distance = $fact['attributes']['distance'] ?? null;

        return $distance !== null
            ? sprintf('%s · %s pts away', $this->num($fact['price']), number_format(abs((float) $distance)))
            : $this->num($fact['price']);
    }

    /** "24,200 · 449.6L" — the level and the open interest sitting on it. */
    private function wall(?array $fact): ?string
    {
        if ($fact === null || $fact['price'] === null) {
            return null;
        }

        $oi = $fact['attributes']['oi'] ?? null;

        return $oi !== null
            ? sprintf('%s · %s', $this->num($fact['price']), $this->oi((int) $oi))
            : $this->num($fact['price']);
    }

    /**
     * The engine already classifies each wall's intent (defending / neutral / covering) from its
     * OI change, so this reports those two facts rather than deriving a new one.
     */
    private function defenders(?array $call, ?array $put): ?string
    {
        $callIntent = $call['attributes']['intent'] ?? null;
        $putIntent = $put['attributes']['intent'] ?? null;

        if ($callIntent === null && $putIntent === null) {
            return null;
        }

        $parts = [];
        if ($callIntent !== null) {
            $parts[] = 'Call '.$callIntent;
        }
        if ($putIntent !== null) {
            $parts[] = 'Put '.$putIntent;
        }

        return implode(' · ', $parts);
    }

    /** "Put 23,500 → 24,150" — where the wall moved, stated as the engine recorded it. */
    private function migration(?array $fact): ?string
    {
        if ($fact === null) {
            return null;
        }

        $a = $fact['attributes'];
        if (! isset($a['from'], $a['to'], $a['side'])) {
            return null;
        }

        return sprintf('%s %s → %s', ucfirst((string) $a['side']), $this->num((float) $a['from']), $this->num((float) $a['to']));
    }

    /** Solved live from the ATM strike's premium — the engine does not store IV. */
    private function atmIv(?OptionChainCapture $capture): ?string
    {
        if ($capture === null || $capture->atm_strike === null) {
            return null;
        }

        $atm = (float) $capture->atm_strike;
        $row = $this->greeks->forCapture($capture)
            ->first(fn ($g) => abs($g->strike - $atm) < 0.01);

        $iv = $row?->ce?->iv ?? $row?->pe?->iv;

        return $iv !== null ? number_format($iv * 100, 1).'%' : null;
    }

    /**
     * NOT AVAILABLE, deliberately. IV Rank is today's IV as a percentile of its own history, and
     * the warehouse stores no IV — it is solved on read from premiums and discarded. Ranking
     * against the handful of sessions currently captured would produce a number that looks like a
     * percentile and is not one, so the field stays empty until IV is persisted per capture.
     *
     * Persisting it is cheap (the solver already runs) and is the unlock — see the product audit's
     * gap list, item 2, which flags it as non-backfillable: every uncaptured session's IV is lost.
     */
    private function ivRank(string $symbol): ?string
    {
        return null;
    }

    private function asOf(array $facts, ?OptionChainCapture $capture): ?string
    {
        $ts = collect($facts)->pluck('formed_at_ts')->filter()->max()
            ?? $capture?->captured_at;

        return $ts !== null
            ? CarbonImmutable::parse($ts)->timezone('Asia/Kolkata')->format('d M H:i')
            : null;
    }

    private function num(float $v): string
    {
        return number_format($v, 0);
    }

    /** Index chains carry millions of contracts, MCX hundreds — pick the unit from the number. */
    private function oi(int $oi): string
    {
        return match (true) {
            $oi >= 1_000_000 => number_format($oi / 100000, 1).'L',
            $oi >= 10_000 => number_format($oi / 1000, 1).'K',
            default => number_format($oi),
        };
    }
}
