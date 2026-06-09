<?php

namespace App\Livewire\Market;

use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\Models\InstrumentMaster;
use Livewire\Component;

/**
 * KN-2 live market watch. Polls live quotes from Kotak for a per-user watchlist of
 * Kotak instruments and renders LTP / change / OHLC. The watchlist is the only state
 * (session-persisted); quotes are fetched fresh each poll — never stored.
 */
class LiveMarketWatch extends Component
{
    /**
     * Fixed index strip — underlying name => [futures segment, display label], in
     * render order. Kotak's REST getQuote rejects index SPOT tokens ("valid neosymbol"),
     * so the strip quotes the front-month index FUTURE as a proxy (trades within points
     * of spot, and is a quotable scrip). True spot LTP needs the NEO websocket (KN-3).
     */
    private const INDICES = [
        'NIFTY'      => ['nse_fo', 'Nifty 50'],
        'BANKNIFTY'  => ['nse_fo', 'Bank Nifty'],
        'FINNIFTY'   => ['nse_fo', 'Fin Nifty'],
        'MIDCPNIFTY' => ['nse_fo', 'Midcap Nifty'],
        'SENSEX'     => ['bse_fo', 'Sensex'],
        'BANKEX'     => ['bse_fo', 'Bankex'],
    ];

    /** @var array<int, int> instrument_master ids (source='kotak') */
    public array $watch = [];
    public string $search = '';
    public ?string $error = null;

    public function mount(): void
    {
        $this->watch = session('market_watch', $this->defaultWatch());
    }

    /**
     * Front-month index futures, one per underlying, ordered as INDICES and decorated
     * with the index display label + the contract's expiry. The nearest non-expired
     * expiry is the front month.
     *
     * @return \Illuminate\Support\Collection<int, InstrumentMaster>
     */
    private function featuredIndices(): \Illuminate\Support\Collection
    {
        $futures = InstrumentMaster::query()
            ->where('source', 'kotak')
            ->whereIn('name', array_keys(self::INDICES))
            ->whereIn('instrument_type', ['FUTIDX', 'IF'])
            ->whereNull('option_type')
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', now()->toDateString())
            ->orderBy('expiry_date')
            ->get();

        return collect(self::INDICES)
            ->map(function ($meta, $name) use ($futures) {
                [$segment, $label] = $meta;
                $front = $futures->first(fn ($f) => $f->name === $name && $f->exchange === $segment);
                if ($front === null) {
                    return null;
                }
                $front->display_label = $label;
                $front->proxy_note = 'Front-month future · '.$front->expiry_date->format('d M');

                return $front;
            })
            ->filter()
            ->values();
    }

    /** @return array<int, int> */
    private function defaultWatch(): array
    {
        return InstrumentMaster::query()
            ->where('source', 'kotak')->where('exchange', 'nse_cm')
            ->whereIn('symbol', ['RELIANCE-EQ', 'TCS-EQ', 'INFY-EQ', 'HDFCBANK-EQ', 'SBIN-EQ'])
            ->pluck('id')->all();
    }

    public function add(int $id): void
    {
        if (! in_array($id, $this->watch, true)) {
            $this->watch[] = $id;
            session(['market_watch' => $this->watch]);
        }
        $this->search = '';
    }

    public function remove(int $id): void
    {
        $this->watch = array_values(array_filter($this->watch, fn ($x) => $x !== $id));
        session(['market_watch' => $this->watch]);
    }

    public function render(MarketQuoteProvider $quotes, BrokerSessionProvider $sessions)
    {
        $instruments = InstrumentMaster::query()->whereIn('id', $this->watch)->get()
            ->sortBy(fn ($i) => array_search($i->id, $this->watch, true))->values();

        $indices = $this->featuredIndices();

        $connected = false;
        $quoteMap = [];
        try {
            $connected = $sessions->isConnected(auth()->id());
            $toQuote = $indices->concat($instruments)->unique('id');
            if ($connected && $toQuote->isNotEmpty()) {
                $quoteMap = $quotes->quotesFor($toQuote);
            }
            $this->error = null;
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
        }

        $results = strlen($this->search) >= 2
            ? InstrumentMaster::query()->where('source', 'kotak')
                ->where(fn ($q) => $q->where('symbol', 'like', "%{$this->search}%")->orWhere('name', 'like', "%{$this->search}%"))
                ->orderBy('symbol')->limit(8)->get()
            : collect();

        return view('livewire.market.live-market-watch', compact('instruments', 'indices', 'quoteMap', 'connected', 'results'));
    }
}
