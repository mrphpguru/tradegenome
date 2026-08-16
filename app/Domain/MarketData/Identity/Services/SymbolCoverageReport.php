<?php

namespace App\Domain\MarketData\Identity\Services;

use App\Domain\MarketData\Identity\DTOs\SymbolCoverage;
use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\Identity\Enums\CoverageStatus;
use App\Domain\MarketData\MarketServices\PriceBasisResolver;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Answers, per configured symbol: does it resolve to a canonical instrument that actually holds
 * m1 history — and if not, why not?
 *
 * This is a RESOLUTION report, which is why it exists alongside `market:data-health` rather than
 * inside it: that command reports coverage for instruments already known to be collected, and so
 * cannot see a symbol whose bars are sitting on an instrument nobody resolves to. That blind spot
 * is precisely the failure this reports.
 *
 * Read-only and deterministic: a pure projection of instruments + instrument_bars, no clock, no
 * writes, no provider calls. The same database always yields the same report.
 *
 * It never falls back. Where a symbol has no canonical history the report says so — the retired
 * `market_candles` is not consulted, because a coverage report that quietly counts retired rows
 * would certify the exact gap it exists to expose.
 */
final class SymbolCoverageReport
{
    public function __construct(
        private readonly PriceBasisResolver $basis,
        private readonly ActiveCollectionCatalog $collection,
    ) {}

    /**
     * @param  list<string>|null  $symbols  null = the configured capture watch set
     * @param  CarbonImmutable|null  $asOf  the instant front-month is resolved at
     * @return list<SymbolCoverage>
     */
    public function forSymbols(?array $symbols = null, ?CarbonImmutable $asOf = null): array
    {
        $symbols ??= $this->configuredSymbols();

        return array_map(fn (string $s) => $this->forSymbol($s, $asOf), array_values($symbols));
    }

    /**
     * @param  CarbonImmutable|null  $asOf  when front-month is resolved. Defaulted at the EDGE
     *                                      (here, a reporting tool) rather than inside the
     *                                      resolver, which must never read a clock.
     */
    public function forSymbol(string $symbol, ?CarbonImmutable $asOf = null): SymbolCoverage
    {
        $symbol = strtoupper(trim($symbol));
        $asOf ??= CarbonImmutable::now('UTC');
        $basis = $this->basis->basisFor($symbol);
        $instrument = $this->basis->resolve($symbol, $asOf);
        $resolvedAsOf = $basis?->isAsOfDependent() === true ? $asOf->format('Y-m-d H:i:s') : null;

        if ($instrument === null) {
            return new SymbolCoverage(
                symbol: $symbol, basis: $basis,
                canonicalKey: null, kind: null, segment: null,
                m1Rows: 0, earliest: null, latest: null, duplicates: 0,
                status: CoverageStatus::IdentityMissing,
                resolvedAsOf: $resolvedAsOf,
            );
        }

        $stats = $this->barStats($instrument->id);
        $segment = $this->segmentCode($instrument->exchange_segment_id);

        if ($stats->bar_count > 0) {
            return new SymbolCoverage(
                symbol: $symbol,
                basis: $basis,
                canonicalKey: $instrument->canonical_key,
                kind: $instrument->kind,
                segment: $segment,
                m1Rows: $stats->bar_count,
                earliest: $stats->earliest,
                latest: $stats->latest,
                duplicates: $this->duplicateCount($instrument->id),
                status: CoverageStatus::Resolved,
                resolvedAsOf: $resolvedAsOf,
            );
        }

        // Resolution landed somewhere empty. A sibling holding history is still reported — but for
        // a DECLARED basis that is not a defect, it is the declaration working: BANKNIFTY declared
        // `index` with no index bars must read NO BARS, not quietly borrow its futures. Only an
        // undeclared symbol resolving away from its own data is a resolution defect.
        $sibling = $this->richestSibling((int) $instrument->underlying_id, $instrument->id);

        $status = match (true) {
            $sibling === null => CoverageStatus::NoBars,
            $basis !== null => CoverageStatus::NoBars,
            default => CoverageStatus::BarsOnOtherInstrument,
        };

        return new SymbolCoverage(
            symbol: $symbol,
            basis: $basis,
            canonicalKey: $instrument->canonical_key,
            kind: $instrument->kind,
            segment: $segment,
            m1Rows: 0,
            earliest: null,
            latest: null,
            duplicates: 0,
            status: $status,
            barsFoundOn: $sibling?->canonical_key,
            barsFoundOnRows: $sibling === null ? null : (int) $sibling->bar_count,
            resolvedAsOf: $resolvedAsOf,
        );
    }

    /**
     * The symbols to report on: whatever COLLECTION currently authorises.
     *
     * Policies are the runtime authority; `config('marketdata.capture.underlyings')` is seed/onboard
     * metadata (see ActiveCollectionCatalog). Iterating the config would make this report blind to
     * any market onboarded through the Control Centre — which writes policies and never touches
     * config — so a coverage report built on it would certify a universe it had not actually looked
     * at. Config is used only when no policy exists at all, which is a fresh install.
     *
     * @return list<string>
     */
    public function configuredSymbols(): array
    {
        $fromPolicies = $this->collection->collectingUnderlyingNames();

        if ($fromPolicies !== []) {
            return $fromPolicies;
        }

        return array_values(array_filter(array_map(
            fn ($u) => is_array($u) ? ($u['name'] ?? null) : null,
            (array) config('marketdata.capture.underlyings', []),
        )));
    }

    /**
     * `bar_count`, not `rows`: ROWS is a reserved word in MySQL 8 and an unquoted alias is a syntax
     * error there — while SQLite (the test connection) accepts it happily, so the failure appears
     * only against a real database.
     */
    private function barStats(int $instrumentId): object
    {
        return DB::table('instrument_bars')
            ->where('instrument_id', $instrumentId)
            ->where('granularity', 'm1')
            ->selectRaw('COUNT(*) AS bar_count, MIN(ts_utc) AS earliest, MAX(ts_utc) AS latest')
            ->first() ?? (object) ['bar_count' => 0, 'earliest' => null, 'latest' => null];
    }

    /**
     * Duplicate (instrument, granularity, timestamp) rows.
     *
     * Structurally impossible — that tuple is the table's primary key — so this is evidence rather
     * than a check that can fail. It is reported because "no duplicates" is a claim the coverage
     * table should be able to substantiate, not one a reader has to take on trust.
     */
    private function duplicateCount(int $instrumentId): int
    {
        return DB::table('instrument_bars')
            ->where('instrument_id', $instrumentId)
            ->where('granularity', 'm1')
            ->select('ts_utc')
            ->groupBy('ts_utc')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();
    }

    /** The sibling instrument under the same underlying holding the most m1 bars, if any. */
    private function richestSibling(int $underlyingId, int $excludeInstrumentId): ?object
    {
        return DB::table('instruments as i')
            ->join('instrument_bars as b', function ($j) {
                $j->on('b.instrument_id', '=', 'i.id')->where('b.granularity', '=', 'm1');
            })
            ->where('i.underlying_id', $underlyingId)
            ->where('i.id', '!=', $excludeInstrumentId)
            ->groupBy('i.id', 'i.canonical_key')
            ->orderByRaw('COUNT(*) DESC')
            ->selectRaw('i.canonical_key, COUNT(*) AS bar_count')
            ->first();
    }

    private function segmentCode(?int $segmentId): ?string
    {
        return $segmentId === null
            ? null
            : DB::table('exchange_segments')->where('id', $segmentId)->value('code');
    }
}
