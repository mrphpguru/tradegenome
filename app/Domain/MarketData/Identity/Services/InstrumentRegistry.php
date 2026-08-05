<?php

namespace App\Domain\MarketData\Identity\Services;

use App\Domain\MarketData\Identity\Models\Instrument;

/**
 * Canonical instrument resolution + the bridge to the legacy candle store.
 *
 * P1 is additive: `market_candles` still keys on the legacy (instrument string,
 * contract_expiry) pair. This registry owns the single mapping between a canonical
 * Instrument and that legacy key, so the new read facade (MarketDataRepository) returns
 * exactly the same rows the old readers did — preserving all existing business logic.
 *
 * Legacy storage convention (unchanged by P1):
 *   index/spot          → (UNDERLYING, '')
 *   continuous_future   → (UNDERLYING, null)   // null = no contract filter: read the series as
 *                                              //        currently stored. P2 relabels to 'front'.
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

        return $matches->first(fn (Instrument $i) => in_array($i->kind, [Instrument::KIND_INDEX, Instrument::KIND_SPOT, Instrument::KIND_EQUITY], true))
            ?? $matches->first(fn (Instrument $i) => $i->kind === Instrument::KIND_CONTINUOUS_FUTURE);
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
            Instrument::KIND_CONTINUOUS_FUTURE => null, // read the continuous series as stored (P2 → 'front')
            Instrument::KIND_FUTURE => optional($instrument->expiry_date)->toDateString(),
            default => '', // spot / index
        };

        return ['instrument' => $underlying, 'contract_expiry' => $contractExpiry];
    }
}
