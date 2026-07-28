<?php

namespace App\Domain\MarketData\Services\Spot;

use App\Domain\MarketData\Contracts\SpotQuoteStrategy;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\KotakQuoteProvider;

/**
 * Spot via Kotak — last in the default order because its cash-index quote is the one that does NOT
 * work today: prod logs 2026-07-28 show `getQuote` rejecting the index row with "Please pass valid
 * neosymbol values" on every capture cycle, which is what left NIFTY/BANKNIFTY/SENSEX with a null
 * spot_ref. The instrument row resolves fine (kotak / nse_cm / NIFTY); the neosymbol format for a
 * cash-index row is what's wrong.
 *
 * Kept registered rather than deleted: the option board it captures is still the primary source,
 * and once the neosymbol format is confirmed this becomes a working third fallback with no
 * structural change. Until then it degrades to null like any other unavailable provider.
 */
final class KotakSpotStrategy implements SpotQuoteStrategy
{
    private const CASH_EXCHANGE = ['nse_fo' => 'nse_cm', 'bse_fo' => 'bse_cm'];

    public function __construct(private readonly KotakQuoteProvider $quotes) {}

    public function provider(): string
    {
        return 'kotak';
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
            ->where('source', 'kotak')->where('exchange', $exchange)->where('name', $underlying)
            ->whereNull('option_type')->whereNull('expiry_date')
            ->first();

        if ($row === null) {
            return null;
        }

        try {
            $ltp = ($this->quotes->quotesFor([$row])[$row->id] ?? null)?->ltp;
        } catch (\Throwable) {
            return null;
        }

        return ($ltp !== null && $ltp > 0) ? (float) $ltp : null;
    }
}
