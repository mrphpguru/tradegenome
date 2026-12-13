<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Providers\SmartApiMarketDataProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * MD-4 — Bloomberg-style price terminal. A dark, dense candlestick surface over the live
 * SmartAPI historical-candle source (used directly, not via the config-switched MFE/MAE
 * binding, so it shows real candles regardless of MARKETDATA_CANDLE_PROVIDER). Any
 * instrument_master row (index / future / stock / active option) can be charted; data is
 * fetched on-demand and pushed to TradingView Lightweight Charts via a browser event.
 */
#[Layout('layouts.terminal')]
class PriceTerminal extends Component
{
    /** Interval value => label (Timeframe enum backed values). */
    public const TIMEFRAMES = ['m5' => '5M', 'm15' => '15M', 'h1' => '1H', 'd1' => '1D'];

    /** Range key => [days back, default-friendly label]. */
    public const RANGES = ['1D' => 1, '1W' => 7, '1M' => 30, '3M' => 90, '1Y' => 365];

    public string $query = '';

    public ?int $instrumentId = null;

    public string $timeframe = 'd1';

    public string $range = '3M';

    public ?string $error = null;

    /** Header stats for the selected instrument (server-rendered). */
    public array $meta = [];

    /** Candle + volume payloads for the chart (pushed to JS). */
    public array $series = [];

    public array $volume = [];

    public function mount(): void
    {
        $default = InstrumentMaster::query()
            ->where('source', 'smartapi')->where('is_active', true)
            ->where('symbol', 'RELIANCE-EQ')->first()
            ?? InstrumentMaster::query()
                ->where('source', 'smartapi')->where('is_active', true)
                ->whereNull('option_type')->where('exchange', 'NSE')->first();

        if ($default !== null) {
            $this->select($default->id);
        }
    }

    /** @return Collection<int, InstrumentMaster> */
    public function getResultsProperty(): Collection
    {
        $q = trim($this->query);
        if (strlen($q) < 2) {
            return collect();
        }

        return InstrumentMaster::query()
            ->where('source', 'smartapi')->where('is_active', true)
            ->where(fn ($w) => $w->where('symbol', 'like', $q.'%')->orWhere('name', 'like', $q.'%'))
            ->orderByRaw('CASE WHEN symbol = ? THEN 0 ELSE 1 END', [$q])
            ->orderBy('expiry_date')
            ->limit(25)
            ->get();
    }

    public function select(int $instrumentId): void
    {
        $row = InstrumentMaster::query()->where('source', 'smartapi')->find($instrumentId);
        if ($row === null) {
            return;
        }

        $this->instrumentId = $row->id;
        $this->query = '';
        $this->loadCandles();
    }

    public function setTimeframe(string $timeframe): void
    {
        if (array_key_exists($timeframe, self::TIMEFRAMES)) {
            $this->timeframe = $timeframe;
            $this->loadCandles();
        }
    }

    public function setRange(string $range): void
    {
        if (array_key_exists($range, self::RANGES)) {
            $this->range = $range;
            $this->loadCandles();
        }
    }

    private function loadCandles(): void
    {
        $row = $this->instrumentId ? InstrumentMaster::find($this->instrumentId) : null;
        if ($row === null) {
            return;
        }

        $to = CarbonImmutable::now();
        $from = $to->subDays(self::RANGES[$this->range])->startOfDay();
        $tf = Timeframe::from($this->timeframe);

        try {
            $candles = app(SmartApiMarketDataProvider::class)->candlesForRow($row, $from, $to, $tf);
            $this->error = $candles === [] ? 'No candles returned for this window.' : null;
        } catch (\Throwable $e) {
            $this->error = 'Could not load candles: '.$e->getMessage();
            $candles = [];
        }

        $isDaily = $tf === Timeframe::D1;
        $series = [];
        $volume = [];
        foreach ($candles as $c) {
            // Lightweight Charts: daily as 'Y-m-d' (tz-free); intraday as epoch shifted to
            // IST wall-clock so the axis reads in market time on the UTC-based scale.
            $time = $isDaily ? $c->timestamp->format('Y-m-d') : ($c->timestamp->getTimestamp() + 19800);
            $up = (float) $c->close >= (float) $c->open;
            $series[] = [
                'time' => $time,
                'open' => (float) $c->open, 'high' => (float) $c->high,
                'low' => (float) $c->low, 'close' => (float) $c->close,
            ];
            $volume[] = ['time' => $time, 'value' => (float) ($c->volume ?? 0), 'color' => $up ? '#16a34a66' : '#dc262666'];
        }

        $this->series = $series;
        $this->volume = $volume;
        $this->meta = $this->buildMeta($row, $candles);

        $this->dispatch('chart-data', series: $series, volume: $volume);
    }

    /** @param array<int, Candle> $candles */
    private function buildMeta(InstrumentMaster $row, array $candles): array
    {
        $first = $candles[0] ?? null;
        $last = $candles[array_key_last($candles)] ?? null;

        $change = ($first && $last) ? (float) $last->close - (float) $first->open : 0.0;
        $pct = ($first && (float) $first->open != 0.0) ? $change / (float) $first->open * 100 : 0.0;

        return [
            'symbol' => (string) $row->symbol,
            'name' => (string) $row->name,
            'exchange' => (string) $row->exchange,
            'expiry' => $row->expiry_date?->format('d M Y'),
            'last' => $last ? (float) $last->close : null,
            'change' => round($change, 2),
            'pct' => round($pct, 2),
            'high' => $last ? max(array_map(fn ($c) => (float) $c->high, $candles)) : null,
            'low' => $last ? min(array_map(fn ($c) => (float) $c->low, $candles)) : null,
            'bars' => count($candles),
            'up' => $change >= 0,
        ];
    }

    public function render()
    {
        return view('livewire.market.price-terminal', [
            'results' => $this->results,
            'timeframes' => self::TIMEFRAMES,
            'ranges' => array_keys(self::RANGES),
        ]);
    }
}
