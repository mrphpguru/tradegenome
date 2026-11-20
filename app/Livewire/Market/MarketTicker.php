<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;

/**
 * Global live-price ticker rendered in the app shell (every page). Shows the front-future price
 * (future_ref) of each tracked underlying — captured every minute — with the day's change vs the
 * first capture of the session. Read-only, global market data (not user-scoped).
 *
 * Polls every 30s; the warehouse query is throttled by a short cache so many pages/polls don't
 * hammer it. "Live" = the 1-min capture cadence, not sub-second streaming.
 */
class MarketTicker extends Component
{
    /** Display order: NSE indices first, then MCX commodities. */
    private const ORDER = ['NIFTY', 'BANKNIFTY', 'FINNIFTY', 'MIDCPNIFTY', 'SENSEX', 'CRUDEOIL', 'NATURALGAS', 'GOLD', 'SILVER'];

    public function render()
    {
        $raw = Cache::remember('market:ticker', now()->addSeconds(15), fn () => $this->collect());

        $now = now();
        $items = array_map(function (array $r) use ($now) {
            $age = (int) round(abs(CarbonImmutable::createFromTimestamp($r['ts'])->diffInSeconds($now)));
            $chgAbs = $r['open'] !== null ? $r['price'] - $r['open'] : null;
            $chgPct = ($r['open'] !== null && $r['open'] != 0.0) ? $chgAbs / $r['open'] * 100 : null;

            return [
                'symbol' => $r['symbol'],
                'market' => $r['market'],
                'price' => $r['price'],
                'changeAbs' => $chgAbs,
                'changePct' => $chgPct,
                'age' => $age,
                'fresh' => $age <= 180,
            ];
        }, $raw);

        return view('livewire.market.market-ticker', ['items' => $items]);
    }

    /**
     * One row per underlying: latest price (MAX id), day open (MIN id today), captured-at. Returns
     * plain scalar arrays — cache-serializer safe (learned the hard way with the candle dropdowns).
     *
     * @return array<int, array{symbol: string, market: string, price: float, open: ?float, ts: int}>
     */
    private function collect(): array
    {
        $specs = collect(config('marketdata.capture.underlyings', []))->keyBy('name');

        // the newest capture of each ticker symbol: one index read each on (underlying, id) (F51); shown only when it
        // carries a price, as before
        $latest = collect(self::ORDER)
            ->map(fn (string $sym) => OptionChainCapture::query()->select('underlying', 'future_ref', 'captured_at')
                ->where('underlying', $sym)->orderByDesc('id')->first())
            ->filter(fn ($row) => $row !== null && $row->future_ref !== null)->keyBy('underlying');

        $out = [];
        foreach (self::ORDER as $sym) {
            $row = $latest->get($sym);
            if ($row === null || $row->future_ref === null) {
                continue; // instrument not captured (yet) in this warehouse
            }

            // Day change is measured against the first capture on THIS instrument's own latest
            // trading day (NSE and MCX close at different times, so a shared "session" is wrong) —
            // which is today while the market runs, else the most recent day that has data.
            $day = CarbonImmutable::parse($row->captured_at)->timezone('Asia/Kolkata');
            $open = OptionChainCapture::query()
                ->where('underlying', $sym)
                ->whereBetween('captured_at', [$day->startOfDay(), $day->endOfDay()])
                ->whereNotNull('future_ref')
                ->orderBy('captured_at')
                ->value('future_ref');

            $out[] = [
                'symbol' => $sym,
                'market' => strtoupper($specs->get($sym)['session'] ?? 'nse'),
                'price' => (float) $row->future_ref,
                'open' => $open !== null ? (float) $open : null,
                'ts' => $row->captured_at->timestamp,
            ];
        }

        return $out;
    }
}
