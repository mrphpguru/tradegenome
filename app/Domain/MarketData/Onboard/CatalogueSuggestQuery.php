<?php

namespace App\Domain\MarketData\Onboard;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Typeahead over the broker scrip master for the onboard page.
 *
 * @see docs/api-work/MARKET_ONBOARD_PAGE.md
 *
 * Two properties of `instrument_master` drive this design (both measured against the live
 * 543k-row catalogue, see the perf note below):
 *
 * 1. Search must be left-anchored. `%foo%` cannot use an index and costs ~2.5s per keystroke;
 *    `foo%` rides `instrument_option_lookup` (name) / `instrument_master_symbol_index` (symbol)
 *    and costs ~1ms. The name-discovery pass deliberately omits source/is_active so MySQL can
 *    keep a pure index scan — those filters are re-applied in the summary pass.
 * 2. Detail must be aggregated, never hydrated. RELIANCE alone has 615 rows (604 of them option
 *    strikes); the page only ever needs distinct expiries, so every detail read is a GROUP BY.
 *
 * Rows are additionally partitioned by venue family: RELIANCE exists on NSE, BSE, NFO and BFO
 * with *different* expiry calendars (NFO 25-Aug vs BFO 26-Aug). Collapsing them into one
 * suggestion produced a wrong venue label and an expiry list that mixed two exchanges.
 */
final class CatalogueSuggestQuery
{
    /** Cash segment + its derivative segment are one tradeable venue to the employee. */
    private const VENUE_FAMILIES = [
        'NSE' => ['NSE', 'NFO'],
        'BSE' => ['BSE', 'BFO'],
        'MCX' => ['MCX'],
        'CDS' => ['CDS', 'BCD'],
    ];

    /** Ranking order when the same name exists on several venues. */
    private const VENUE_PRIORITY = ['NSE' => 0, 'MCX' => 1, 'BSE' => 2, 'CDS' => 3];

    private const FUT_TYPES = ['FUTSTK', 'FUTIDX', 'FUTCOM', 'FUTCUR', 'FUTIRC', 'FUTIRT'];

    private const OPT_TYPES = ['OPTSTK', 'OPTIDX', 'OPTCOM', 'OPTCUR', 'OPTFUT'];

    /** Indices carry an explicit type; a blank type is a bond/SGB far more often than an index. */
    private const INDEX_TYPES = ['AMXIDX', 'INDEX'];

    /** MCX spot/continuous marker row, e.g. CRUDEOILCOM. */
    private const COMMODITY_SPOT_TYPES = ['COMDTY'];

    private const MAX_FUTURE_EXPIRIES = 8;

    private const MAX_OPTION_EXPIRIES = 10;

    /** Bounded symbol-index read used only when the name pass under-fills. */
    private const SYMBOL_FALLBACK_SCAN = 200;

    /**
     * @return list<CatalogueSuggestion>
     */
    public function suggest(string $query, int $limit = 10): array
    {
        $q = strtoupper(trim($query));
        if (mb_strlen($q) < 2) {
            return [];
        }

        $names = $this->candidateNames($q, $limit * 3);
        if ($names === []) {
            return [];
        }

        $summary = $this->summaryRows($names)->groupBy(
            fn (object $r) => $this->groupKey((string) $r->name, (string) $r->exchange)
        );

        $out = [];
        foreach ($summary as $key => $rows) {
            [$name, $venue] = explode('|', (string) $key, 2);
            $suggestion = $this->buildSuggestion($name, $venue, $rows, expiries: null);
            if ($suggestion !== null) {
                $out[] = $suggestion;
            }
        }

        usort($out, fn (CatalogueSuggestion $a, CatalogueSuggestion $b) => $this->rank($a, $q) <=> $this->rank($b, $q));

        return array_slice($out, 0, $limit);
    }

    /**
     * Full detail for one catalogue entry, including live expiries.
     */
    public function findByName(string $name, ?string $venue = null): ?CatalogueSuggestion
    {
        $name = strtoupper(trim($name));
        if ($name === '') {
            return null;
        }

        $rows = $this->summaryRows([$name]);
        if ($rows->isEmpty()) {
            return null;
        }

        $byVenue = $rows->groupBy(fn (object $r) => $this->venueFamily((string) $r->exchange));

        $venue = $venue !== null ? strtoupper($venue) : null;
        $pick = $venue !== null && $byVenue->has($venue)
            ? $venue
            : $byVenue->keys()->sortBy(fn ($v) => self::VENUE_PRIORITY[$v] ?? 99)->first();

        if ($pick === null) {
            return null;
        }

        return $this->buildSuggestion(
            $name,
            (string) $pick,
            $byVenue->get($pick),
            expiries: $this->expiryRows($name, self::VENUE_FAMILIES[$pick] ?? [$pick]),
        );
    }

    /**
     * Left-anchored discovery. Name first (indexed, ~1ms); symbol only fills the remainder,
     * since the scrip master's `name` already holds the underlying employees type.
     *
     * @return list<string>
     */
    private function candidateNames(string $q, int $limit): array
    {
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';

        $names = DB::table('instrument_master')
            ->where('name', 'like', $like)
            ->distinct()
            ->orderBy('name')
            ->limit($limit)
            ->pluck('name');

        if ($names->count() < $limit) {
            // Deliberately no GROUP BY: grouping this range by `name` forces a filesort over
            // every matching strike (measured 2.5s for "CRUD"). A bounded, symbol-ordered read
            // stays inside the index and is de-duplicated in PHP instead.
            $names = $names->concat(
                DB::table('instrument_master')
                    ->where('symbol', 'like', $like)
                    ->orderBy('symbol')
                    ->limit(self::SYMBOL_FALLBACK_SCAN)
                    ->pluck('name')
            );
        }

        return $names
            ->filter(fn ($n) => trim((string) $n) !== '')
            ->map(fn ($n) => strtoupper(trim((string) $n)))
            ->unique()
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * One row per (name, exchange, instrument_type) — never per strike.
     *
     * @param  list<string>  $names
     * @return Collection<int, object>
     */
    private function summaryRows(array $names): Collection
    {
        return collect(DB::table('instrument_master')
            ->where('source', 'smartapi')
            ->where('is_active', true)
            ->whereIn('name', $names)
            ->groupBy('name', 'exchange', 'instrument_type')
            ->get([
                'name',
                'exchange',
                'instrument_type',
                DB::raw('COUNT(*) as row_count'),
                DB::raw('MIN(symbol) as sample_symbol'),
                DB::raw("SUM(CASE WHEN symbol LIKE '%-EQ' THEN 1 ELSE 0 END) as eq_count"),
                DB::raw('SUM(CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END) as dateless_count'),
            ]));
    }

    /**
     * Distinct upcoming expiries with their strike depth — aggregated, so a 2,771-strike
     * NIFTY chain still costs one grouped read.
     *
     * @param  list<string>  $exchanges
     * @return Collection<int, object>
     */
    private function expiryRows(string $name, array $exchanges): Collection
    {
        return collect(DB::table('instrument_master')
            ->where('source', 'smartapi')
            ->where('is_active', true)
            ->where('name', $name)
            ->whereIn('exchange', $exchanges)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', CarbonImmutable::now()->toDateString())
            ->groupBy('instrument_type', 'expiry_date')
            ->orderBy('expiry_date')
            ->get([
                'instrument_type',
                'expiry_date',
                DB::raw('COUNT(*) as row_count'),
            ]));
    }

    /**
     * @param  Collection<int, object>  $rows
     * @param  Collection<int, object>|null  $expiries  null = suggestion list (expiries not needed yet)
     */
    private function buildSuggestion(string $name, string $venue, Collection $rows, ?Collection $expiries): ?CatalogueSuggestion
    {
        $types = $rows->map(fn (object $r) => strtoupper((string) $r->instrument_type))->unique();

        $hasFutures = $types->intersect(self::FUT_TYPES)->isNotEmpty();
        $hasOptions = $types->intersect(self::OPT_TYPES)->isNotEmpty();
        $hasIndexRow = $types->intersect(self::INDEX_TYPES)->isNotEmpty();

        $eqRow = $rows->first(fn (object $r) => (int) $r->eq_count > 0);
        // BSE cash rows carry no -EQ suffix; require derivatives so bonds/SGBs don't look tradeable.
        $bareCashRow = $rows->first(fn (object $r) => trim((string) $r->instrument_type) === ''
            && (int) $r->dateless_count > 0
            && ! str_contains((string) $r->sample_symbol, '-'));
        $hasCashRow = $eqRow !== null || ($bareCashRow !== null && ($hasFutures || $hasOptions));

        $marketType = match (true) {
            $venue === 'MCX' => CatalogueSuggestion::TYPE_COMMODITY,
            $venue === 'CDS' => CatalogueSuggestion::TYPE_FOREX,
            $hasIndexRow || ($types->contains('FUTIDX') && ! $hasCashRow) => CatalogueSuggestion::TYPE_INDEX,
            default => CatalogueSuggestion::TYPE_EQUITY,
        };

        $isIndex = $marketType === CatalogueSuggestion::TYPE_INDEX;
        $isCommodity = $marketType === CatalogueSuggestion::TYPE_COMMODITY;

        $hasCash = ! $isIndex && ! $isCommodity && $hasCashRow;
        $hasIndex = $isIndex && ($hasIndexRow || $types->contains('FUTIDX'));
        $hasContinuous = $isCommodity && ($types->intersect(self::COMMODITY_SPOT_TYPES)->isNotEmpty() || $hasFutures);

        if (! $hasCash && ! $hasIndex && ! $hasContinuous && ! $hasFutures && ! $hasOptions) {
            return null;
        }

        [$futureExpiries, $optionExpiries] = $this->splitExpiries($expiries);

        $onboardable = true;
        $reason = null;
        if ($marketType === CatalogueSuggestion::TYPE_FOREX && ! $hasFutures && ! $hasOptions) {
            $onboardable = false;
            $reason = 'Not available yet — needs a data feed';
        }

        return new CatalogueSuggestion(
            symbol: $name,
            displayName: $this->displayName($name, $rows, $isIndex),
            marketType: $marketType,
            venue: $venue,
            hasCash: $hasCash,
            hasIndex: $hasIndex,
            hasContinuous: $hasContinuous,
            hasFutures: $hasFutures,
            hasOptions: $hasOptions,
            futureExpiries: $futureExpiries,
            optionExpiries: $optionExpiries,
            onboardable: $onboardable,
            unavailableReason: $reason,
        );
    }

    /**
     * @param  Collection<int, object>|null  $expiries
     * @return array{0: list<array{date: string, label: string, contracts: int}>, 1: list<array{date: string, label: string, contracts: int}>}
     */
    private function splitExpiries(?Collection $expiries): array
    {
        if ($expiries === null) {
            return [[], []];
        }

        $map = function (Collection $rows, int $take): array {
            return $rows
                ->groupBy(fn (object $r) => CarbonImmutable::parse($r->expiry_date)->toDateString())
                ->map(fn (Collection $g, string $date) => [
                    'date' => $date,
                    'label' => CarbonImmutable::parse($date)->format('d M Y'),
                    'contracts' => (int) $g->sum('row_count'),
                ])
                ->sortKeys()
                ->take($take)
                ->values()
                ->all();
        };

        $futures = $expiries->filter(
            fn (object $r) => in_array(strtoupper((string) $r->instrument_type), self::FUT_TYPES, true)
        );
        $options = $expiries->filter(
            fn (object $r) => in_array(strtoupper((string) $r->instrument_type), self::OPT_TYPES, true)
        );

        return [$map($futures, self::MAX_FUTURE_EXPIRIES), $map($options, self::MAX_OPTION_EXPIRIES)];
    }

    /**
     * Indices ship a human label on their index row (`Nifty 50`, `Nifty Bank`); everything else
     * only has the shouty underlying key.
     *
     * @param  Collection<int, object>  $rows
     */
    private function displayName(string $name, Collection $rows, bool $isIndex): string
    {
        if ($isIndex) {
            $indexRow = $rows->first(
                fn (object $r) => in_array(strtoupper((string) $r->instrument_type), self::INDEX_TYPES, true)
            );
            $label = trim((string) ($indexRow->sample_symbol ?? ''));
            if ($label !== '' && ! preg_match('/\d{2}[A-Z]{3}\d{2}/', strtoupper($label))) {
                return $label;
            }
        }

        return $name === strtoupper($name) && strlen($name) > 3
            ? Str::title(strtolower($name))
            : $name;
    }

    private function groupKey(string $name, string $exchange): string
    {
        return strtoupper(trim($name)).'|'.$this->venueFamily($exchange);
    }

    private function venueFamily(string $exchange): string
    {
        $exchange = strtoupper(trim($exchange));
        foreach (self::VENUE_FAMILIES as $family => $segments) {
            if (in_array($exchange, $segments, true)) {
                return $family;
            }
        }

        return $exchange;
    }

    /**
     * Exact match first, then shortest name, then preferred venue, then alphabetical — so "ACC"
     * beats "ACCELERATE", NSE beats BSE, and equal-scoring names keep a stable order.
     *
     * @return array{int, int, int, string}
     */
    private function rank(CatalogueSuggestion $s, string $q): array
    {
        return [
            strtoupper($s->symbol) === $q ? 0 : 1,
            strlen($s->symbol),
            self::VENUE_PRIORITY[$s->venue] ?? 99,
            $s->symbol,
        ];
    }
}
