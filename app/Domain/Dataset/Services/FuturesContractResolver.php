<?php

namespace App\Domain\Dataset\Services;

use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Resolves the futures contract(s) for an underlying (Dataset Explorer, Phase 5).
 * MCX/futures candles live on the dated FUTCOM contract — the COMDTY/continuous token
 * carries no history — so the candle ingest needs the real contract. Crucially, on MCX
 * the *nearest-expiry* contract is NOT the active one (liquidity/data roll off early), so
 * the active contract is chosen by data recency (in the command), not by expiry here.
 * Deterministic given $asOf; reads the instrument master only.
 */
final class FuturesContractResolver
{
    /** SmartAPI futures instrument types across segments (MCX commodity, index, stock, currency). */
    private const FUTURES_TYPES = ['FUTCOM', 'FUTIDX', 'FUTSTK', 'FUTCUR'];

    /** The nearest non-expired contract (cheap heuristic; may have already rolled off on MCX). */
    public function frontMonth(string $underlying, string $exchange, ?CarbonImmutable $asOf = null): ?InstrumentMaster
    {
        return $this->candidates($underlying, $exchange, $asOf)->first();
    }

    /**
     * All non-expired futures contracts for the underlying, ordered nearest-expiry first.
     * The active contract is picked from these by data recency.
     *
     * @return Collection<int, InstrumentMaster>
     */
    public function candidates(string $underlying, string $exchange, ?CarbonImmutable $asOf = null): Collection
    {
        $asOf ??= CarbonImmutable::now();

        return InstrumentMaster::query()
            ->where('name', strtoupper($underlying))
            ->where('exchange', $exchange)
            ->whereIn('instrument_type', self::FUTURES_TYPES)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', $asOf->toDateString())
            ->orderBy('expiry_date')
            ->get();
    }
}
