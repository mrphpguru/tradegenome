<?php

namespace App\Domain\MarketData\Services\Spot;

use App\Domain\MarketData\Contracts\SpotQuoteStrategy;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\SmartApiQuoteProvider;

/**
 * Spot via SmartAPI — the default primary. Verified live on prod 2026-07-28: AMXIDX rows exist for
 * every captured index (NIFTY 99926000, BANKNIFTY 99926009, SENSEX 99919000 on BSE, FINNIFTY,
 * MIDCPNIFTY) and quote cleanly.
 */
final class SmartApiSpotStrategy implements SpotQuoteStrategy
{
    /** Canonical capture segment → the cash exchange holding this provider's index rows. */
    private const CASH_EXCHANGE = ['nse_fo' => 'NSE', 'bse_fo' => 'BSE'];

    /**
     * SmartAPI keeps a second, non-charting placeholder row per index (instrument_type NULL) —
     * only the AMXIDX row is the real spot instrument (InstrumentResolver::INDEX_TYPE).
     */
    private const INDEX_TYPE = 'AMXIDX';

    public function __construct(private readonly SmartApiQuoteProvider $quotes) {}

    public function provider(): string
    {
        return 'smartapi';
    }

    public function supports(string $canonicalSegment): bool
    {
        return isset(self::CASH_EXCHANGE[$canonicalSegment]);
    }

    public function spotFor(string $underlying, string $canonicalSegment): ?float
    {
        $exchange = self::CASH_EXCHANGE[$canonicalSegment] ?? null;
        if ($exchange === null) {
            return null;
        }

        $row = InstrumentMaster::query()
            ->where('source', 'smartapi')->where('exchange', $exchange)->where('name', $underlying)
            ->where('instrument_type', self::INDEX_TYPE)
            ->whereNull('option_type')->whereNull('expiry_date')
            ->first();

        if ($row === null) {
            return null;
        }

        try {
            $ltp = ($this->quotes->quotesFor([$row])[$row->id] ?? null)?->ltp;
        } catch (\Throwable) {
            return null;   // the resolver logs the fallback; a strategy never throws
        }

        return ($ltp !== null && $ltp > 0) ? (float) $ltp : null;
    }
}
