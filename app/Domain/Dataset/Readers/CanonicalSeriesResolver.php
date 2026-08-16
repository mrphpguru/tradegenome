<?php

namespace App\Domain\Dataset\Readers;

use Illuminate\Support\Facades\DB;

/**
 * Turns a DatasetQuery's `instrument` + `contractExpiry` into canonical instrument ids.
 *
 * The two stores name things differently, and this is the whole of the difference:
 *
 *   market_candles   instrument='CRUDEOIL', contract_expiry='front'   (a NAME and a convention)
 *   instrument_bars  instrument_id=57                                 (a canonical identity)
 *
 * Kept apart from the reader because the replay layer needs exactly the same mapping, and two
 * copies of "what does 'front' mean" is how a backtest and a chart quietly disagree about which
 * contract they were looking at.
 *
 * Nothing here is provider-aware. A canonical instrument is the same instrument whoever supplied
 * its bars.
 */
final class CanonicalSeriesResolver
{
    /** The legacy convention for "whatever contract is nearest expiry right now". */
    public const FRONT = 'front';

    /**
     * The instrument to read when the query names no specific contract.
     *
     * An unqualified name means the cash/index series — 'NIFTY' with no expiry is the index, not a
     * futures contract. Returns null rather than guessing at a substitute.
     */
    public function spotOrIndex(string $instrument): ?int
    {
        return DB::table('instruments')
            ->whereIn('kind', ['index', 'equity', 'spot'])
            ->where('symbol', $instrument)
            ->where('is_active', true)
            ->value('id');
    }

    /** A specific dated contract: 'NIFTY' + 2026-08-25. */
    public function datedContract(string $instrument, string $expiry): ?int
    {
        return $this->futuresFor($instrument)
            ->where('i.expiry_date', $expiry)
            ->value('i.id');
    }

    /**
     * The dated contracts that make up a continuous front-month series, oldest expiry first.
     *
     * `front` is NOT an instrument. The frozen identity model says real dated futures are canonical
     * and a continuous series is a derived READ, so this returns the contracts and lets the reader
     * stitch them — rather than inventing a synthetic instrument whose bars nobody ever observed.
     *
     * @return list<array{id: int, expiry: string}>
     */
    public function frontMonthChain(string $instrument): array
    {
        return $this->futuresFor($instrument)
            ->whereNotNull('i.expiry_date')
            ->orderBy('i.expiry_date')
            ->get(['i.id', 'i.expiry_date'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'expiry' => (string) $r->expiry_date])
            ->all();
    }

    /**
     * Futures for an underlying, matched by the underlying's symbol rather than by parsing the
     * contract symbol. 'CRUDEOIL19AUG26FUT' starting with 'CRUDEOIL' is a naming convention, and
     * convention-matching is how BANKNIFTY contracts end up inside a NIFTY series.
     */
    private function futuresFor(string $instrument): \Illuminate\Database\Query\Builder
    {
        return DB::table('instruments as i')
            ->join('underlyings as u', 'u.id', '=', 'i.underlying_id')
            ->where('i.kind', 'future')
            ->where('i.is_active', true)
            ->where('u.symbol', $instrument);
    }
}
