<?php

namespace App\Livewire\Market;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Data Explorer — read-only browser over the canonical bar store (instrument_bars). Filter by underlying /
 * provider / granularity / segment / date and see the bars exactly as stored, with the contract each belongs to
 * (a dated future's expiry, else spot / index / perpetual). Global market data — not user-scoped — gated by the
 * route middleware.
 */
class CandleBrowser extends Component
{
    use WithPagination;

    /** Columns the header may sort by — whitelist so $sort can't inject arbitrary SQL. */
    private const SORTABLE = [
        'ts' => 'b.ts_utc', 'instrument' => 'u.symbol', 'segment' => 's.code', 'source' => 'b.provider',
        'granularity' => 'b.granularity', 'contract_expiry' => 'i.expiry_date', 'open' => 'b.open', 'high' => 'b.high',
        'low' => 'b.low', 'close' => 'b.close', 'volume' => 'b.volume', 'oi' => 'b.open_interest',
    ];

    #[Url]
    public string $instrument = '';

    #[Url]
    public string $source = '';

    #[Url]
    public string $granularity = 'm1';  // the store's time index is (granularity, ts_utc): a sort by time stays an index read

    #[Url]
    public string $segment = '';

    #[Url]
    public string $from = '';      // bars from this date (IST)

    #[Url]
    public string $to = '';        // bars to this date (IST)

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
        if (! array_key_exists($column, self::SORTABLE)) {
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
        $sort = array_key_exists($this->sort, self::SORTABLE) ? $this->sort : 'ts';
        $dir = $this->dir === 'asc' ? 'asc' : 'desc';
        $ist = fn (string $d, bool $end) => ($end ? CarbonImmutable::parse($d, 'Asia/Kolkata')->endOfDay()
            : CarbonImmutable::parse($d, 'Asia/Kolkata')->startOfDay())->utc()->format('Y-m-d H:i:s');

        $candles = DB::table('instrument_bars as b')
            ->join('instruments as i', 'i.id', '=', 'b.instrument_id')
            ->leftJoin('underlyings as u', 'u.id', '=', 'i.underlying_id')
            ->leftJoin('exchange_segments as s', 's.id', '=', 'i.exchange_segment_id')
            ->when($this->instrument !== '', fn ($q) => $q->where('u.symbol', $this->instrument))
            ->when($this->source !== '', fn ($q) => $q->where('b.provider', $this->source))
            ->when($this->granularity !== '', fn ($q) => $q->where('b.granularity', $this->granularity))
            ->when($this->segment !== '', fn ($q) => $q->where('s.code', $this->segment))
            ->when($this->from !== '', fn ($q) => $q->where('b.ts_utc', '>=', $ist($this->from, false)))
            ->when($this->to !== '', fn ($q) => $q->where('b.ts_utc', '<=', $ist($this->to, true)))
            ->orderBy(self::SORTABLE[$sort], $dir)
            ->orderBy('b.instrument_id', $dir)  // tie-break in the same direction: a time sort stays an index read
            ->select(['b.ts_utc', 'b.open', 'b.high', 'b.low', 'b.close', 'b.volume', 'b.open_interest', 'b.provider',
                'b.granularity', 'i.kind', 'i.expiry_date', 'u.symbol', 's.code'])
            // simplePaginate avoids a COUNT(*) over millions of rows; prev/next is enough for a raw-data explorer.
            ->simplePaginate(50)
            ->through(fn ($r) => (object) [
                'ts' => CarbonImmutable::parse($r->ts_utc, 'UTC'), 'instrument' => (string) $r->symbol, 'segment' => (string) $r->code,
                'source' => $r->provider, 'granularity' => $r->granularity,
                'contract_expiry' => $r->expiry_date !== null ? CarbonImmutable::parse($r->expiry_date)->toDateString() : (string) $r->kind,
                'open' => $r->open, 'high' => $r->high, 'low' => $r->low, 'close' => $r->close,
                'volume' => $r->volume, 'oi' => $r->open_interest,
            ]);

        $dims = $this->dimensions();

        return view('livewire.market.candle-browser', [
            'candles' => $candles,
            'sort' => $sort,
            'dir' => $dir,
            'instruments' => $dims['instruments'],
            'sources' => $dims['sources'],
            'granularities' => $dims['granularities'],
            'segments' => $dims['segments'],
        ]);
    }

    /**
     * The filter choices: underlyings and segments of instruments that have bars (a loose scan of the primary key's
     * leading column), providers and granularities stored. Cached — they change when a market is onboarded.
     *
     * @return array{instruments: array<int, string>, granularities: array<int, string>, sources: array<int, string>, segments: array<int, string>}
     */
    private function dimensions(): array
    {
        return Cache::remember('bars:dims', now()->addHours(6), function () {
            $ids = DB::table('instrument_bars')->distinct()->pluck('instrument_id');
            $held = DB::table('instruments as i')->whereIn('i.id', $ids)
                ->leftJoin('underlyings as u', 'u.id', '=', 'i.underlying_id')
                ->leftJoin('exchange_segments as s', 's.id', '=', 'i.exchange_segment_id')
                ->get(['u.symbol', 's.code']);

            return [
                'instruments' => $held->pluck('symbol')->filter()->unique()->sort()->values()->all(),
                'segments' => $held->pluck('code')->filter()->unique()->sort()->values()->all(),
                'granularities' => DB::table('instrument_bars')->distinct()->orderBy('granularity')->pluck('granularity')->all(),
                'sources' => DB::table('provider_capabilities')->distinct()->orderBy('provider')->pluck('provider')->all(),  // small table; a DISTINCT over the bars is a full scan
            ];
        });
    }
}
