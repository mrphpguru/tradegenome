<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\ChainHistoryPoint;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Historical PCR + max-pain series over a date range, derived on read from the stored
 * EOD captures (MD-2 ③ bhavcopy) — the backtesting/analysis read model. One point per
 * trading day; nothing cached or stored.
 */
final class OptionChainHistory
{
    /**
     * @return Collection<int, ChainHistoryPoint>
     */
    public function series(
        string $underlying,
        CarbonImmutable $from,
        CarbonImmutable $to,
        int $bandSpan = 5,
        string $source = 'bhavcopy',
    ): Collection {
        // One point per day: the nearest expiry (the backfill may keep every expiry of a day, e.g. NIFTY,
        // marketdata.backfill.all_expiries); the series stays the auto-rolled nearest chain it always was. The day's
        // pick is made on the light capture rows first and only those captures' strikes are loaded: loading every
        // expiry's strikes for 90 days ran PHP out of memory (128 MB, 21 Dec 2026).
        $ids = OptionChainCapture::query()
            ->select(['id', 'captured_at', 'expiry_date'])
            ->where('underlying', $underlying)
            ->where('source', $source)
            ->whereDate('captured_at', '>=', $from->toDateString())
            ->whereDate('captured_at', '<=', $to->toDateString())
            ->orderBy('captured_at')
            ->get()
            ->groupBy(fn (OptionChainCapture $c) => $c->captured_at->timezone('Asia/Kolkata')->toDateString())
            ->map(fn ($day) => $day->sortBy(fn (OptionChainCapture $c) => $c->expiry_date->toDateString())->first()->id)
            ->values()
            ->all();
        $points = [];
        foreach (array_chunk($ids, 50) as $chunk) {
            $captures = OptionChainCapture::with(['strikes' => fn ($q) => $q->select(['id', 'capture_id', 'strike', 'ce_oi', 'pe_oi'])])
                ->whereIn('id', $chunk)->orderBy('captured_at')->get();
            foreach ($captures as $c) {
                $points[] = $this->toPoint($c, $bandSpan);
            }
        }

        // Second pass: realized return from each day to the next trading day's price.
        $out = [];
        foreach ($points as $i => $p) {
            $next = $points[$i + 1] ?? null;
            $ret = ($next && $p->futureRef && $next->futureRef)
                ? round(($next->futureRef - $p->futureRef) / $p->futureRef * 100, 2)
                : null;
            $out[] = $p->withNextReturn($ret);
        }

        return collect($out);
    }

    private function toPoint(OptionChainCapture $c, int $bandSpan): ChainHistoryPoint
    {
        $rows = $c->strikes->map(fn ($s) => [
            'strike' => (float) $s->strike, 'ce' => (int) $s->ce_oi, 'pe' => (int) $s->pe_oi,
        ])->all();

        $pe = (int) array_sum(array_column($rows, 'pe'));
        $ce = (int) array_sum(array_column($rows, 'ce'));
        $atm = $c->atm_strike !== null ? (float) $c->atm_strike : null;

        $band = $atm !== null ? ChainMath::band($rows, $atm, $bandSpan) : [];
        $bandPe = (int) array_sum(array_column($band, 'pe'));
        $bandCe = (int) array_sum(array_column($band, 'ce'));

        return new ChainHistoryPoint(
            date: $c->captured_at->timezone('Asia/Kolkata')->toDateString(),
            expiry: $c->expiry_date->toDateString(),
            futureRef: $c->future_ref !== null ? (float) $c->future_ref : null,
            atmStrike: $atm,
            pcrFull: ChainMath::pcr($pe, $ce),
            pcrBand: $atm !== null ? ChainMath::pcr($bandPe, $bandCe) : null,
            maxPain: ChainMath::maxPain($rows),
            totalPeOi: $pe,
            totalCeOi: $ce,
        );
    }

    /** Underlyings that actually have stored EOD history, for the UI selector. */
    public function availableUnderlyings(string $source = 'bhavcopy'): Collection
    {
        return OptionChainCapture::where('source', $source)
            ->distinct()->orderBy('underlying')->pluck('underlying');
    }
}
