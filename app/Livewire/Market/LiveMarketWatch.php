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
    /** @var array<int, int> instrument_master ids (source='kotak') */
    public array $watch = [];
    public string $search = '';
    public ?string $error = null;

    public function mount(): void
    {
        $this->watch = session('market_watch', $this->defaultWatch());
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

        $connected = false;
        $quoteMap = [];
        try {
            $connected = $sessions->isConnected(auth()->id());
            if ($connected && $instruments->isNotEmpty()) {
                $quoteMap = $quotes->quotesFor($instruments);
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

        return view('livewire.market.live-market-watch', compact('instruments', 'quoteMap', 'connected', 'results'));
    }
}
