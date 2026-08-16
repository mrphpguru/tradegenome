<?php

namespace App\Domain\MarketData\MarketServices;

use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Services\InstrumentRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * MARKET SERVICES — symbol + as-of → the canonical instrument whose bars a symbol's facts describe.
 *
 * Sits beside {@see FrontMonthResolver} for the same reason that one does: several engines need
 * "which series is NIFTY?" and independent answers drift. Structure, Replay and the coverage report
 * all resolve here, so they cannot disagree about which instrument a symbol means.
 *
 * TWO INVARIANTS, both load-bearing:
 *
 *   PB-1 · The declaration wins. Basis comes from config('structure.price_basis'), never from what
 *          data happens to exist. A symbol declared `index` with no index bars resolves to the index
 *          and reports nothing — it does NOT quietly become the future. Substituting series changes
 *          what every derived fact means, and doing it silently makes the change undetectable.
 *
 *   PB-2 · Explicit as-of. Front month is a role that moves; resolving it requires a date, and this
 *          class never reads the clock. A resolver that called now() would be right in production
 *          and wrong in every replay while still returning a plausible contract — the defect would
 *          never surface as an error, only as backtests that do not reproduce.
 */
final class PriceBasisResolver
{
    public function __construct(
        private readonly InstrumentRegistry $instruments,
        private readonly FrontMonthResolver $frontMonth,
    ) {}

    /**
     * The declared basis, or null when the symbol is not declared.
     *
     * Null is not "unknown, guess something" — it means the caller falls back to the identity
     * plane's primary series (index/spot/equity), which can never be a future. Reaching a future
     * requires an explicit declaration.
     */
    public function basisFor(string $symbol): ?PriceBasis
    {
        $declared = (array) config('structure.price_basis.symbols', []);
        $value = $declared[strtoupper(trim($symbol))] ?? null;

        return $value === null ? null : PriceBasis::from($value);
    }

    /** The version stamped alongside facts, so a basis change cannot be reinterpreted silently. */
    public function basisVersion(): string
    {
        return (string) config('structure.price_basis.version', '1');
    }

    /**
     * The instrument to read bars from for $symbol at $asOf.
     *
     * @param  CarbonImmutable  $asOf  required — see PB-2. Under replay this is the cursor.
     */
    public function resolve(string $symbol, CarbonImmutable $asOf): ?Instrument
    {
        $symbol = strtoupper(trim($symbol));

        return match ($this->basisFor($symbol)) {
            PriceBasis::Index => $this->indexInstrument($symbol),
            PriceBasis::FrontMonthFuture => $this->frontMonthInstrument($symbol, $asOf),
            // Undeclared: the identity plane's primary series. Never a future.
            null => $this->instruments->primaryForUnderlying($symbol),
        };
    }

    /**
     * The cash index / spot series.
     *
     * Returns null rather than reaching for a future when no index instrument exists. That null is
     * the whole point of PB-1: it surfaces as "declared index, none exists" instead of a quietly
     * substituted series.
     */
    private function indexInstrument(string $symbol): ?Instrument
    {
        return Instrument::query()
            ->where('is_active', true)
            ->whereIn('kind', [Instrument::KIND_INDEX, Instrument::KIND_SPOT])
            ->whereHas('underlying', fn ($q) => $q->whereRaw('UPPER(symbol) = ?', [$symbol]))
            ->orderBy('id')
            ->first();
    }

    /**
     * The dated contract holding the front-month role at $asOf.
     *
     * Delegates the roll rule to FrontMonthResolver rather than restating it — expiry-week
     * behaviour is exactly where two implementations diverge, and it is also exactly when it
     * matters. Never returns a `continuous_future` row: that kind is retired, and its bars were
     * never observed on any tradeable instrument.
     */
    private function frontMonthInstrument(string $symbol, CarbonImmutable $asOf): ?Instrument
    {
        $productId = DB::table('products as p')
            ->join('underlyings as u', 'u.id', '=', 'p.underlying_id')
            ->whereRaw('UPPER(u.symbol) = ?', [$symbol])
            ->where('p.kind', 'future')
            ->where('p.is_active', true)
            ->orderBy('p.id')
            ->value('p.id');

        return $productId === null ? null : $this->frontMonth->frontMonth((int) $productId, $asOf);
    }
}
