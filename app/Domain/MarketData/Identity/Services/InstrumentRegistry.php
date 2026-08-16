<?php

namespace App\Domain\MarketData\Identity\Services;

use App\Domain\Dataset\Readers\CanonicalSeriesResolver;
use App\Domain\MarketData\Identity\Models\Instrument;

/**
 * Canonical instrument resolution + the bridge to the legacy candle store.
 *
 * `DatasetQuery` still addresses a series by the (instrument string, contract_expiry) pair. This
 * registry owns the single mapping between a canonical Instrument and that pair, so every consumer
 * asks for a series the same way whichever store answers.
 *
 * Series addressing:
 *   index/spot          → (UNDERLYING, '')
 *   continuous_future   → (UNDERLYING, 'front')  // stitched from the dated contracts, not stored
 *   dated future        → (UNDERLYING, 'YYYY-MM-DD')
 *
 * Canonical keys are rendered only by CanonicalKeyBuilder (I-1/I-2).
 */
final class InstrumentRegistry
{
    public function __construct(private readonly CanonicalKeyBuilder $keys) {}

    /**
     * Stable identity string via CanonicalKeyBuilder.
     * `$segmentCode` may be a segment (NSE_IDX, MCX_FUT) or venue (NSE); the builder maps to venue.
     */
    public function canonicalKey(
        string $segmentCode,
        string $underlyingSymbol,
        string $kind,
        ?string $expiry = null,
        ?string $strike = null,
        ?string $optionType = null,
    ): string {
        return $this->keys->forKind(
            $this->keys->venueFromSegment($segmentCode),
            $underlyingSymbol,
            $kind,
            $expiry,
            $strike,
            $optionType,
        );
    }

    public function findByCanonicalKey(string $key): ?Instrument
    {
        return Instrument::query()->where('canonical_key', $key)->first();
    }

    /**
     * The primary canonical instrument for an underlying symbol — the one a consumer reads
     * candles for when it knows only the trader-facing symbol (e.g. an execution's 'NIFTY' /
     * 'CRUDEOIL'). Prefers the index/spot/equity series, else the continuous future. Returns
     * null when the underlying isn't onboarded (e.g. a dated future or option symbol), so the
     * consumer degrades to "no data" rather than guessing.
     */
    public function primaryForUnderlying(string $symbol): ?Instrument
    {
        $symbol = strtoupper(trim($symbol));

        $matches = Instrument::query()
            ->where('is_active', true)
            ->whereHas('underlying', fn ($q) => $q->whereRaw('UPPER(symbol) = ?', [$symbol]))
            ->get();

        // No continuous_future fallback. That kind is retired (migration 2026_07_29_110000): the
        // rows are placeholders that never held observed bars, so resolving to one produced an
        // instrument that silently reads empty. A symbol with no primary series returns null, and
        // reaching its futures requires an explicit front_month_future basis declaration.
        return $matches->first(fn (Instrument $i) => in_array($i->kind, [Instrument::KIND_INDEX, Instrument::KIND_SPOT, Instrument::KIND_EQUITY], true));
    }

    /** Idempotent upsert of a canonical instrument by its canonical_key. */
    public function ensure(string $canonicalKey, array $attributes): Instrument
    {
        return Instrument::query()->updateOrCreate(
            ['canonical_key' => $canonicalKey],
            $attributes + ['canonical_key' => $canonicalKey],
        );
    }

    /**
     * The legacy (market_candles) storage key for a canonical instrument. `contract_expiry`
     * is nullable: null means "no contract filter" — used for the continuous series in P1,
     * which reads the rows exactly as currently stored (P2 introduces an explicit 'front'
     * label). The reader treats null as "don't filter on contract_expiry".
     *
     * @return array{instrument: string, contract_expiry: ?string}
     */
    public function legacyStorageKey(Instrument $instrument): array
    {
        $underlying = strtoupper((string) ($instrument->underlying?->symbol ?? $instrument->symbol));

        $contractExpiry = match ($instrument->kind) {
            // A continuous contract holds no bars of its own — it is stitched from whichever dated
            // contract was front-month at each minute. `null` used to mean "read it as stored",
            // which the canonical reader interprets as the cash/index series: a continuous
            // instrument then resolved to an index that does not exist, and read back empty.
            Instrument::KIND_CONTINUOUS_FUTURE => CanonicalSeriesResolver::FRONT,
            Instrument::KIND_FUTURE => optional($instrument->expiry_date)->toDateString(),
            default => '', // spot / index
        };

        return ['instrument' => $underlying, 'contract_expiry' => $contractExpiry];
    }
}
