<?php

namespace App\Domain\MarketData\ControlCenter;

use App\Domain\MarketData\MarketServices\StorageEstimator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read model behind the Market Data Control Center (docs/api-work/MARKET_DATA_CONTROL_CENTER.md).
 *
 * SLICE A IS READ-ONLY BY CONSTRUCTION — nothing here writes. That ordering is deliberate: an
 * operator who cannot yet see the platform's true state has no basis for changing it, and this
 * page's first job is ending the situation where "is it actually collecting?" is answered by
 * opening a SQL client.
 *
 * GRAIN. Rows are Assets, Products or Instruments — never broker rows. Product is the default for
 * derivatives because that is the level collection policy is WRITTEN at: NIFTY lists ~1,900 option
 * contracts and nobody configures them individually. This is the platform's own principle applied
 * to the UI — identity is universal and cheap, collection is a policy decision.
 *
 * PERFORMANCE. Every aggregate is computed in SQL, never by loading rows into PHP. The /admin/markets
 * 504 came from PHP-aggregating 290k rows; this page has to survive a universe two orders of
 * magnitude larger.
 */
final class ControlCenterReadModel
{
    public const GRAIN_ASSET = 'asset';

    public const GRAIN_PRODUCT = 'product';

    public const GRAIN_INSTRUMENT = 'instrument';

    /** A fact stream is stale if nothing has landed within this many multiples of its cadence. */
    private const STALE_CADENCE_MULTIPLE = 3;

    public function __construct(private readonly StorageEstimator $estimator) {}

    /**
     * Market switchboard rows: one per option product with an option_chain policy.
     * DABUR (catalogue-only) never appears here.
     *
     * @return Collection<int, object>
     */
    public function marketUniverseRows(): Collection
    {
        return DB::table('collection_policies as cp')
            ->join('products as p', function ($j) {
                $j->on('p.id', '=', 'cp.scope_id')->where('cp.scope_type', '=', 'product');
            })
            ->join('underlyings as u', 'u.id', '=', 'p.underlying_id')
            ->leftJoin('exchanges as e', 'e.id', '=', 'p.exchange_id')
            ->where('cp.fact_type', ActiveCollectionCatalog::FACT_OPTION_CHAIN)
            ->orderBy('u.symbol')
            ->get([
                'u.id as asset_id',
                'u.symbol',
                'u.name as asset_name',
                'u.asset_class',
                'p.id as product_id',
                'p.code as product_code',
                'e.code as venue',
                'cp.is_active',
                'cp.live_enabled',
                'cp.provider_precedence',
                'cp.selector',
            ]);
    }

    /** Sortable columns → how each row yields its comparable value. */
    public const SORTABLE = ['name', 'kind', 'venue', 'health', 'providers', 'facts', 'rows', 'storage'];

    /**
     * @param  array{search?: string, venue?: string, kind?: string, collection?: string}  $filters
     * @return Collection<int, EntityRow>
     */
    public function rows(string $grain, array $filters = [], string $sort = 'name', string $direction = 'asc'): Collection
    {
        $rows = match ($grain) {
            self::GRAIN_ASSET => $this->assetRows($filters),
            self::GRAIN_INSTRUMENT => $this->instrumentRows($filters),
            default => $this->productRows($filters),
        };

        return $this->sorted($rows, $sort, $direction);
    }

    /**
     * Sorting happens in PHP, over an already-bounded set: asset and product grains are tens of
     * rows and the instrument grain is capped at 500. Three of the sortable columns — health,
     * projected rows and storage — are DERIVED rather than stored, so they cannot be ordered in SQL
     * without either persisting a projection (which the design forbids, because a stored estimate
     * goes stale and then lies) or duplicating the estimator in a query.
     *
     * When the instrument grain outgrows its cap this must become a windowed SQL sort over the
     * stored columns, with the derived ones sorted only within the loaded page.
     *
     * @param  Collection<int, EntityRow>  $rows
     * @return Collection<int, EntityRow>
     */
    private function sorted(Collection $rows, string $sort, string $direction): Collection
    {
        if (! in_array($sort, self::SORTABLE, true)) {
            $sort = 'name';
        }

        $descending = $direction === 'desc';

        // Rows with nothing to compare (no health, no estimate) always sink to the bottom rather
        // than flipping to the top on a descending sort — "unknown" is not an extreme value.
        $missing = $descending ? PHP_INT_MIN : PHP_INT_MAX;

        $key = fn (EntityRow $row) => match ($sort) {
            'kind' => $row->kind,
            'venue' => $row->venue !== '' ? $row->venue : ($descending ? '' : 'zzz'),
            'health' => $row->health?->latest()?->getTimestamp() ?? $missing,
            'providers' => count($row->providers),
            'facts' => collect($row->glyphs())->where('enabled', true)->count(),
            'rows' => $row->estimatedRowsPerDay ?? $missing,
            'storage' => $row->estimatedBytesPerDay ?? $missing,
            default => mb_strtolower($row->name),
        };

        return $rows->sortBy($key, SORT_REGULAR, $descending)->values();
    }

    /** @return Collection<int, EntityRow> */
    private function productRows(array $filters): Collection
    {
        $products = DB::table('products as p')
            ->join('underlyings as u', 'u.id', '=', 'p.underlying_id')
            ->join('exchanges as e', 'e.id', '=', 'p.exchange_id')
            ->leftJoin('exchange_segments as s', 's.id', '=', 'p.exchange_segment_id')
            ->when(($filters['search'] ?? '') !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('p.name', 'like', '%'.$filters['search'].'%')
                ->orWhere('p.code', 'like', '%'.$filters['search'].'%')
                ->orWhere('u.symbol', 'like', '%'.$filters['search'].'%')))
            ->when(($filters['venue'] ?? '') !== '', fn ($q) => $q->where('e.code', $filters['venue']))
            ->when(($filters['kind'] ?? '') !== '', fn ($q) => $q->where('p.kind', $filters['kind']))
            ->orderBy('u.symbol')->orderBy('p.kind')
            ->get([
                'p.id', 'p.code', 'p.name', 'p.kind', 'p.exchange_segment_id',
                'u.symbol as asset', 'e.code as venue',
                's.session_open', 's.session_close',
            ]);

        if ($products->isEmpty()) {
            return collect();
        }

        $ids = $products->pluck('id')->all();
        $counts = $this->instrumentCountsByProduct($ids);
        $policies = $this->policiesByScope('product', $ids);
        $providers = $this->providersByProduct($ids);
        $health = $this->healthByProduct($ids);

        return $products->map(function ($product) use ($counts, $policies, $providers, $health) {
            $scoped = $policies->get($product->id, collect());
            $sessionMinutes = $this->estimator->sessionMinutes($product->session_open, $product->session_close);
            $instrumentCount = (int) ($counts[$product->id] ?? 0);

            $estimate = $this->estimator->forPolicies($scoped->map(function ($policy) use ($instrumentCount, $sessionMinutes) {
                $policy->instrument_count = $instrumentCount;
                $policy->session_minutes = $sessionMinutes;

                return $policy;
            }));

            return new EntityRow(
                grain: self::GRAIN_PRODUCT,
                id: (int) $product->id,
                reference: $this->reference('P', (int) $product->id),
                name: (string) $product->name,
                asset: (string) $product->asset,
                kind: (string) $product->kind,
                venue: (string) $product->venue,
                instrumentCount: $instrumentCount,
                providers: $providers->get($product->id, collect())->all(),
                facts: $this->factSummary($scoped),
                estimatedRowsPerDay: $estimate['rows'],
                estimatedBytesPerDay: $estimate['bytes'],
                health: $health[$product->id] ?? null,
            );
        })->values();
    }

    /** @return Collection<int, EntityRow> */
    private function instrumentRows(array $filters): Collection
    {
        $instruments = DB::table('instruments as i')
            ->leftJoin('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('underlyings as u', 'u.id', '=', 'i.underlying_id')
            ->leftJoin('exchanges as e', 'e.id', '=', 'p.exchange_id')
            ->where('i.is_active', true)
            ->when(($filters['search'] ?? '') !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('i.canonical_key', 'like', '%'.$filters['search'].'%')
                ->orWhere('i.symbol', 'like', '%'.$filters['search'].'%')))
            ->when(($filters['venue'] ?? '') !== '', fn ($q) => $q->where('e.code', $filters['venue']))
            ->when(($filters['kind'] ?? '') !== '', fn ($q) => $q->where('i.kind', $filters['kind']))
            ->orderBy('i.canonical_key')
            ->limit(500)
            ->get(['i.id', 'i.canonical_key', 'i.display_name', 'i.kind', 'i.product_id', 'i.expiry_date',
                'u.symbol as asset', 'e.code as venue']);

        if ($instruments->isEmpty()) {
            return collect();
        }

        $ids = $instruments->pluck('id')->all();
        $providers = $this->providersByInstrument($ids);
        $capabilities = $this->capabilitiesByInstrument($ids);

        return $instruments->map(fn ($instrument) => new EntityRow(
            grain: self::GRAIN_INSTRUMENT,
            id: (int) $instrument->id,
            reference: $this->reference('I', (int) $instrument->id),
            name: (string) ($instrument->display_name ?? $instrument->canonical_key),
            asset: (string) ($instrument->asset ?? ''),
            kind: (string) $instrument->kind,
            venue: (string) ($instrument->venue ?? ''),
            instrumentCount: 1,
            providers: $providers->get($instrument->id, collect())->all(),
            // At instrument grain the declared CAPABILITY is shown, not policy: policy is written at
            // product level, so showing per-instrument policy here would imply a control that does
            // not exist yet (instrument overrides arrive with slice B).
            facts: $capabilities->get($instrument->id, collect())->all(),
            estimatedRowsPerDay: null,
            estimatedBytesPerDay: null,
            health: null,
            expiresOn: $instrument->expiry_date !== null ? CarbonImmutable::parse($instrument->expiry_date) : null,
        ))->values();
    }

    /** @return Collection<int, EntityRow> */
    private function assetRows(array $filters): Collection
    {
        $assets = DB::table('underlyings as u')
            ->leftJoin('products as p', 'p.underlying_id', '=', 'u.id')
            ->leftJoin('instruments as i', fn ($j) => $j->on('i.product_id', '=', 'p.id')->where('i.is_active', '=', true))
            ->when(($filters['search'] ?? '') !== '', fn ($q) => $q->where('u.symbol', 'like', '%'.$filters['search'].'%'))
            ->groupBy('u.id', 'u.symbol', 'u.name', 'u.asset_class')
            ->orderBy('u.symbol')
            ->get([
                'u.id', 'u.symbol', 'u.name', 'u.asset_class',
                DB::raw('COUNT(DISTINCT p.id) as product_count'),
                DB::raw('COUNT(DISTINCT i.id) as instrument_count'),
            ]);

        return $assets->map(fn ($asset) => new EntityRow(
            grain: self::GRAIN_ASSET,
            id: (int) $asset->id,
            reference: $this->reference('A', (int) $asset->id),
            name: (string) $asset->name,
            asset: (string) $asset->symbol,
            kind: (string) $asset->asset_class,
            venue: '',
            instrumentCount: (int) $asset->instrument_count,
            providers: [],
            facts: [],
            estimatedRowsPerDay: null,
            estimatedBytesPerDay: null,
            health: null,
            productCount: (int) $asset->product_count,
        ))->values();
    }

    // ── aggregate helpers · all SQL-side ───────────────────────────────────────────────────────

    /** @return array<int, int> */
    private function instrumentCountsByProduct(array $productIds): array
    {
        // Aliased, not `pluck(DB::raw('COUNT(*)'), …)`: an unaliased raw expression gives the
        // resulting stdClass a column name the pluck key cannot address, and it silently yields
        // nothing rather than erroring.
        return DB::table('instruments')
            ->whereIn('product_id', $productIds)->where('is_active', true)
            ->groupBy('product_id')
            ->selectRaw('product_id, COUNT(*) as instrument_count')
            ->pluck('instrument_count', 'product_id')
            ->map(fn ($n) => (int) $n)->all();
    }

    /** @return Collection<int, Collection<int, object>> */
    private function policiesByScope(string $scopeType, array $scopeIds): Collection
    {
        return DB::table('collection_policies')
            ->where('scope_type', $scopeType)->whereIn('scope_id', $scopeIds)
            ->get()->groupBy('scope_id');
    }

    /**
     * Distinct providers mapped anywhere within a product, with how many of its instruments each
     * covers — partial coverage is a real and important state (Kotak maps 24 of 27 NIFTY contracts).
     *
     * @return Collection<int, Collection<int, object>>
     */
    private function providersByProduct(array $productIds): Collection
    {
        return DB::table('provider_instrument_map as m')
            ->join('instruments as i', 'i.id', '=', 'm.instrument_id')
            ->whereIn('i.product_id', $productIds)
            ->groupBy('i.product_id', 'm.provider')
            ->get([
                'i.product_id',
                'm.provider',
                DB::raw('SUM(m.is_active) as mapped'),
                DB::raw('COUNT(*) as total'),
            ])
            ->groupBy('product_id');
    }

    /** @return Collection<int, Collection<int, object>> */
    private function providersByInstrument(array $instrumentIds): Collection
    {
        return DB::table('provider_instrument_map')
            ->whereIn('instrument_id', $instrumentIds)
            ->get(['instrument_id', 'provider', 'provider_token', 'is_active'])
            ->groupBy('instrument_id');
    }

    /** @return Collection<int, Collection<int, string>> */
    private function capabilitiesByInstrument(array $instrumentIds): Collection
    {
        return DB::table('instrument_capabilities')
            ->whereIn('instrument_id', $instrumentIds)
            ->get(['instrument_id', 'capability'])
            ->groupBy('instrument_id')
            ->map(fn ($group) => $group->pluck('capability'));
    }

    /**
     * Freshness per product, from the fact stores themselves rather than a status column that could
     * disagree with them. "Configured" and "actually arriving" are different questions, and this
     * page exists because only the first one was previously visible.
     *
     * @return array<int, ProductHealth>
     */
    private function healthByProduct(array $productIds): array
    {
        $bars = DB::table('instrument_bars as b')
            ->join('instruments as i', 'i.id', '=', 'b.instrument_id')
            ->whereIn('i.product_id', $productIds)
            ->groupBy('i.product_id')
            ->selectRaw('i.product_id, MAX(b.ts_utc) as last_at')
            ->pluck('last_at', 'product_id');

        $quotes = DB::table('instrument_quotes as q')
            ->join('instruments as i', 'i.id', '=', 'q.instrument_id')
            ->whereIn('i.product_id', $productIds)
            ->groupBy('i.product_id')
            ->selectRaw('i.product_id, MAX(q.ts_utc) as last_at')
            ->pluck('last_at', 'product_id');

        $now = CarbonImmutable::now('UTC');
        $health = [];

        foreach ($productIds as $id) {
            $lastBar = $bars[$id] ?? null;
            $lastQuote = $quotes[$id] ?? null;

            $health[$id] = new ProductHealth(
                lastBarAt: $lastBar !== null ? CarbonImmutable::parse($lastBar, 'UTC') : null,
                lastQuoteAt: $lastQuote !== null ? CarbonImmutable::parse($lastQuote, 'UTC') : null,
                now: $now,
                staleAfterMinutes: self::STALE_CADENCE_MULTIPLE,
            );
        }

        return $health;
    }

    /**
     * @param  Collection<int, object>  $policies
     * @return array<string, array{enabled: bool, cadence: ?int, granularity: ?string, prospective: bool}>
     */
    private function factSummary(Collection $policies): array
    {
        $summary = [];
        foreach ($policies as $policy) {
            $summary[$policy->fact_type] = [
                'enabled' => (bool) $policy->is_active,
                'cadence' => $policy->cadence_seconds !== null ? (int) $policy->cadence_seconds : null,
                'granularity' => $policy->granularity,
                'prospective' => (bool) $policy->is_prospective_only,
            ];
        }

        return $summary;
    }

    /** Stable human reference, e.g. TG-P-000004 — what an operator quotes in a conversation. */
    private function reference(string $prefix, int $id): string
    {
        return sprintf('TG-%s-%06d', $prefix, $id);
    }
}
