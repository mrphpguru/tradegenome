<?php

namespace App\Livewire\Market;

use App\Domain\Dataset\Models\MarketCandle;
use Carbon\CarbonImmutable;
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

    #[Url] public string $instrument = '';
    #[Url] public string $source = '';
    #[Url] public string $granularity = '';
    #[Url] public string $segment = '';
    #[Url] public string $from = '';      // ts >= this date (IST)
    #[Url] public string $to = '';        // ts <= this date (IST)

    public function updated(): void
    {
        $this->resetPage();
    }

    public function render()
    {
        $candles = MarketCandle::query()
            ->when($this->instrument !== '', fn ($q) => $q->where('instrument', $this->instrument))
            ->when($this->source !== '', fn ($q) => $q->where('source', $this->source))
            ->when($this->granularity !== '', fn ($q) => $q->where('granularity', $this->granularity))
            ->when($this->segment !== '', fn ($q) => $q->where('segment', $this->segment))
            ->when($this->from !== '', fn ($q) => $q->where('ts', '>=', CarbonImmutable::parse($this->from, 'Asia/Kolkata')->startOfDay()))
            ->when($this->to !== '', fn ($q) => $q->where('ts', '<=', CarbonImmutable::parse($this->to, 'Asia/Kolkata')->endOfDay()))
            ->orderByDesc('ts')
            ->paginate(50);

        return view('livewire.market.candle-browser', [
            'candles' => $candles,
            'instruments' => MarketCandle::query()->distinct()->orderBy('instrument')->pluck('instrument'),
            'sources' => MarketCandle::query()->distinct()->orderBy('source')->pluck('source'),
            'granularities' => MarketCandle::query()->distinct()->orderBy('granularity')->pluck('granularity'),
            'segments' => MarketCandle::query()->distinct()->orderBy('segment')->pluck('segment'),
        ]);
    }
}
