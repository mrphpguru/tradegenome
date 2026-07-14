<?php

namespace App\Livewire\Market;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Data Explorer — read-only browser over the historical-candle warehouse (market_candles).
 * Filter by instrument / source / granularity / segment / expiry / date, see the raw OHLCV(+OI)
 * bars exactly as stored. The `source` column is the provider-provenance audit (SmartAPI today,
 * Dhan later). Global market data — not user-scoped — gated by the route middleware.
 */
class CandleBrowser extends Component
{
    use WithPagination;

    /** Columns the header may sort by — whitelist so $sort can't inject arbitrary SQL. */
    private const SORTABLE = [
        'ts', 'instrument', 'segment', 'source', 'granularity',
        'contract_expiry', 'open', 'high', 'low', 'close', 'volume', 'oi',
    ];

    #[Url]
    public string $instrument = '';

    #[Url]
    public string $source = '';

    #[Url]
    public string $granularity = '';

    #[Url]
    public string $segment = '';

    #[Url]
    public string $from = '';      // ts >= this date (IST)

    #[Url]
    public string $to = '';        // ts <= this date (IST)

    #[Url]
    public string $sort = 'ts';

    #[Url]
    public string $dir = 'desc';

    public function updated(): void
    {
        $this->resetPage();
    }

    /** Click a column header: toggle direction if already sorted by it, else sort asc on it. */
    public function sortBy(string $column): void
    {
        if (! in_array($column, self::SORTABLE, true)) {
            return;
        }

        if ($this->sort === $column) {
            $this->dir = $this->dir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sort = $column;
            $this->dir = 'asc';
        }

        $this->resetPage();
    }

    public function render()
    {
        $sort = in_array($this->sort, self::SORTABLE, true) ? $this->sort : 'ts';
        $dir = $this->dir === 'asc' ? 'asc' : 'desc';

        $candles = MarketCandle::query()
            ->when($this->instrument !== '', fn ($q) => $q->where('instrument', $this->instrument))
            ->when($this->source !== '', fn ($q) => $q->where('source', $this->source))
            ->when($this->granularity !== '', fn ($q) => $q->where('granularity', $this->granularity))
            ->when($this->segment !== '', fn ($q) => $q->where('segment', $this->segment))
            ->when($this->from !== '', fn ($q) => $q->where('ts', '>=', CarbonImmutable::parse($this->from, 'Asia/Kolkata')->startOfDay()))
            ->when($this->to !== '', fn ($q) => $q->where('ts', '<=', CarbonImmutable::parse($this->to, 'Asia/Kolkata')->endOfDay()))
            ->orderBy($sort, $dir)
            ->orderByDesc('id') // stable tie-break so equal-key rows page deterministically
            // simplePaginate avoids the COUNT(*) over market_candles (millions of rows) that made
            // every filter change slow; prev/next is enough for a raw-data explorer.
            ->simplePaginate(50);

        $dims = $this->dimensions();

        return view('livewire.market.candle-browser', [
            'candles' => $candles,
            'frontExpiries' => $this->frontContractExpiries($candles->getCollection()),
            'sort' => $sort,
            'dir' => $dir,
            'instruments' => $dims['instruments'],
            'sources' => $dims['sources'],
            'granularities' => $dims['granularities'],
            'segments' => $this->segments(),
        ]);
    }

    /**
     * `contract_expiry = 'front'` is the continuous front-month series (auto-rolling), not a
     * missing date — so annotate each such row with the actual MCX contract that was front-month
     * on that bar's date (the nearest expiry on/after it). Bounded: one small, day-cached query per
     * distinct MCX instrument on the page, then in-memory resolution.
     *
     * @param  Collection<int, MarketCandle>  $rows
     * @return array<int, string>  candle id => resolved contract expiry (Y-m-d)
     */
    private function frontContractExpiries(Collection $rows): array
    {
        $fronts = $rows->where('contract_expiry', 'front');
        if ($fronts->isEmpty()) {
            return [];
        }

        $expiriesByInstrument = [];
        foreach ($fronts->pluck('instrument')->unique() as $instrument) {
            $expiriesByInstrument[$instrument] = Cache::remember(
                "candles:front-expiries:{$instrument}",
                now()->addHours(6),
                fn () => InstrumentMaster::query()
                    ->where('source', 'smartapi')->where('exchange', 'MCX')
                    ->where('name', $instrument)->where('instrument_type', 'FUTCOM')
                    ->whereNotNull('expiry_date')
                    ->orderBy('expiry_date')
                    ->pluck('expiry_date')
                    ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
                    ->values()->all(),
            );
        }

        $out = [];
        foreach ($fronts as $c) {
            $barDate = $c->ts->toDateString(); // ts is stored IST wall-clock; its naive date is already IST
            foreach ($expiriesByInstrument[$c->instrument] ?? [] as $expiry) {
                if ($expiry >= $barDate) { // first contract expiring on/after the bar = the front month
                    $out[$c->id] = $expiry;
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * instrument / granularity / source come from ONE distinct query on the leading columns of the
     * market_candles_identity index (a loose "index for group-by" scan → ~15ms), not three separate
     * full-table scans. Cached briefly on top of that. Returns plain arrays (cache-serializer safe).
     *
     * @return array{instruments: array<int, string>, granularities: array<int, string>, sources: array<int, string>}
     */
    private function dimensions(): array
    {
        return Cache::remember('candles:dims', now()->addMinutes(30), function () {
            $rows = MarketCandle::query()->toBase()
                ->select('instrument', 'granularity', 'source')
                ->distinct()
                ->get();

            return [
                'instruments' => $rows->pluck('instrument')->unique()->sort()->values()->all(),
                'granularities' => $rows->pluck('granularity')->unique()->sort()->values()->all(),
                'sources' => $rows->pluck('source')->unique()->sort()->values()->all(),
            ];
        });
    }

    /**
     * segment has no index, so DISTINCT is a ~7s full-table scan — but it's a tiny static set
     * (nse_fo/mcx_fo/bse_fo). Cache it for the day so that scan effectively never runs on a request.
     *
     * @return array<int, string>
     */
    private function segments(): array
    {
        return Cache::remember(
            'candles:segments',
            now()->addHours(24),
            fn () => MarketCandle::query()->toBase()->distinct()->orderBy('segment')->pluck('segment')->all(),
        );
    }
}
