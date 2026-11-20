<?php

namespace App\Livewire\Market;

use App\Domain\BrokerFeed\Contracts\BrokerSessionProvider;
use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Livewire\Component;

/**
 * KN-2 live market watch. Two surfaces on one page:
 *   1. A segment switcher (Indices / Commodities / Stocks) over summary cards for everything the
 *      warehouse captures. Segments + their instruments come entirely from
 *      config('marketdata.capture.underlyings') — nothing is hardcoded, and the cards read the
 *      latest captured front-future price so they work for every segment without a live broker.
 *   2. A personal live watchlist table — polls live Kotak quotes for user-chosen instruments.
 * Only the watchlist ids are persisted (session); prices are fetched fresh each poll, never stored.
 */
class LiveMarketWatch extends Component
{
    /** Canonical segment render order; only segments with configured instruments surface. */
    private const SEGMENT_ORDER = ['Indices', 'Commodities', 'Stocks'];

    /** @var array<int, int> instrument_master ids (source='kotak') */
    public array $watch = [];

    public string $search = '';

    public string $segment = 'Indices';

    public ?string $error = null;

    public function mount(): void
    {
        $this->watch = session('market_watch', $this->defaultWatch());
        $this->segment = $this->availableSegments()[0] ?? 'Indices';
    }

    /** Segment a captured underlying belongs to, derived from its futures instrument type. */
    private static function segmentOf(array $underlying): string
    {
        return match ($underlying['fut'][1] ?? '') {
            'FUTCOM' => 'Commodities',
            'FUTSTK' => 'Stocks',
            default => 'Indices',
        };
    }

    /**
     * Segments (in canonical order) that have at least one configured underlying — so a new segment
     * appears the moment its first instrument is added to the capture config.
     *
     * @return array<int, string>
     */
    public function availableSegments(): array
    {
        $present = [];
        foreach (config('marketdata.capture.underlyings', []) as $u) {
            $present[self::segmentOf($u)] = true;
        }

        return array_values(array_filter(self::SEGMENT_ORDER, fn ($s) => isset($present[$s])));
    }

    public function setSegment(string $segment): void
    {
        if (in_array($segment, $this->availableSegments(), true)) {
            $this->segment = $segment;
        }
    }

    /**
     * Summary card per underlying in the active segment, from the warehouse: latest captured
     * front-future price + change vs the first capture of that instrument's latest trading day.
     * Uniform across index / commodity / stock and independent of a live broker session.
     *
     * @return array<int, array{name: string, price: ?float, changePct: ?float, fresh: bool}>
     */
    private function segmentCards(): array
    {
        $names = collect(config('marketdata.capture.underlyings', []))
            ->filter(fn ($u) => self::segmentOf($u) === $this->segment)
            ->pluck('name')->all();

        if ($names === []) {
            return [];
        }

        // the newest capture of each underlying: one index read each on (underlying, id) — the MAX(id) GROUP BY form
        // scanned every capture (0.4–0.8 s, docs/DESIGN_SYSTEM.md F51)
        $latest = collect($names)
            ->map(fn (string $name) => OptionChainCapture::query()->select('underlying', 'future_ref', 'captured_at')
                ->where('underlying', $name)->orderByDesc('id')->first())
            ->filter()->keyBy('underlying');

        $now = now();
        $cards = [];
        foreach ($names as $name) {
            $row = $latest->get($name);
            $price = $row && $row->future_ref !== null ? (float) $row->future_ref : null;
            $changePct = null;
            $fresh = false;

            if ($row !== null && $price !== null) {
                $day = CarbonImmutable::parse($row->captured_at)->timezone('Asia/Kolkata');
                $open = OptionChainCapture::query()
                    ->where('underlying', $name)
                    ->whereBetween('captured_at', [$day->startOfDay(), $day->endOfDay()])
                    ->whereNotNull('future_ref')
                    ->orderBy('captured_at')->value('future_ref');
                if ($open !== null && (float) $open != 0.0) {
                    $changePct = ($price - (float) $open) / (float) $open * 100;
                }
                $age = abs(CarbonImmutable::parse($row->captured_at)->diffInSeconds($now));
                $fresh = $age <= 180;
            }

            $cards[] = ['name' => $name, 'price' => $price, 'changePct' => $changePct, 'fresh' => $fresh];
        }

        return $cards;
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

        return view('livewire.market.live-market-watch', [
            'instruments' => $instruments,
            'quoteMap' => $quoteMap,
            'connected' => $connected,
            'results' => $results,
            'segments' => $this->availableSegments(),
            'activeSegment' => $this->segment,
            'cards' => $this->segmentCards(),
        ]);
    }
}
