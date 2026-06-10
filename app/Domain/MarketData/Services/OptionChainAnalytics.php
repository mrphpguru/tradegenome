<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\ChainStrikeView;
use App\Domain\MarketData\DTOs\OiBuildup;
use App\Domain\MarketData\DTOs\OptionChainView;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Derive-on-read analytics over the stored option-chain archive (MD-2 ②). Nothing
 * is persisted: PCR (full / ATM / ±band), max pain, an ATM-straddle expected range,
 * per-strike ΔOI vs the day's first capture, and underlying OI buildup. Reads the
 * latest capture + that day's opening capture for the same underlying + expiry.
 */
final class OptionChainAnalytics
{
    public function latestView(string $underlying, int $bandSpan = 5): ?OptionChainView
    {
        $latest = OptionChainCapture::with('strikes')
            ->where('underlying', $underlying)
            ->orderByDesc('captured_at')
            ->first();

        if ($latest === null) {
            return null;
        }

        // The day's opening capture (same underlying + expiry) for ΔOI / buildup.
        $open = OptionChainCapture::with('strikes')
            ->where('underlying', $underlying)
            ->whereDate('expiry_date', $latest->expiry_date)
            ->whereDate('captured_at', $latest->captured_at->toDateString())
            ->orderBy('captured_at')
            ->first();

        $openByStrike = ($open && $open->id !== $latest->id)
            ? $open->strikes->keyBy(fn ($s) => (string) (float) $s->strike)
            : collect();

        $strikes = $latest->strikes
            ->sortBy(fn ($s) => (float) $s->strike)
            ->map(function ($s) use ($openByStrike) {
                $prior = $openByStrike->get((string) (float) $s->strike);

                return new ChainStrikeView(
                    strike: (float) $s->strike,
                    ceOi: (int) $s->ce_oi,
                    ceLtp: $s->ce_ltp !== null ? (float) $s->ce_ltp : null,
                    ceOiChange: (int) $s->ce_oi - (int) ($prior->ce_oi ?? $s->ce_oi),
                    peOi: (int) $s->pe_oi,
                    peLtp: $s->pe_ltp !== null ? (float) $s->pe_ltp : null,
                    peOiChange: (int) $s->pe_oi - (int) ($prior->pe_oi ?? $s->pe_oi),
                );
            })
            ->values();

        $atm = $latest->atm_strike !== null ? (float) $latest->atm_strike : null;

        [$expLow, $expHigh] = $this->expectedRange($strikes, $atm, $latest->future_ref !== null ? (float) $latest->future_ref : null);

        return new OptionChainView(
            underlying: $latest->underlying,
            exchange: $latest->exchange,
            expiry: $latest->expiry_date->toDateString(),
            capturedAt: CarbonImmutable::parse($latest->captured_at),
            referenceAt: $open && $open->id !== $latest->id ? CarbonImmutable::parse($open->captured_at) : null,
            futureRef: $latest->future_ref !== null ? (float) $latest->future_ref : null,
            atmStrike: $atm,
            pcrFull: $this->pcr($strikes),
            pcrAtm: $atm !== null ? $this->pcr($strikes->filter(fn ($s) => $s->strike === $atm)) : null,
            pcrBand: $atm !== null ? $this->pcr($this->band($strikes, $atm, $bandSpan)) : null,
            bandSpan: $bandSpan,
            maxPain: $this->maxPain($strikes),
            expectedLow: $expLow,
            expectedHigh: $expHigh,
            buildup: $this->buildup($latest, $open),
            strikes: $strikes,
        );
    }

    /** @param Collection<int, ChainStrikeView> $strikes */
    private function pcr(Collection $strikes): ?float
    {
        $ce = $strikes->sum('ceOi');
        $pe = $strikes->sum('peOi');

        return $ce > 0 ? round($pe / $ce, 2) : null;
    }

    /**
     * The 2·span+1 strikes centred on ATM.
     *
     * @param  Collection<int, ChainStrikeView>  $strikes
     * @return Collection<int, ChainStrikeView>
     */
    private function band(Collection $strikes, float $atm, int $span): Collection
    {
        $ordered = $strikes->values();
        $atmIndex = $ordered->search(fn ($s) => $s->strike === $atm);
        if ($atmIndex === false) {
            return collect();
        }

        return $ordered->slice(max(0, $atmIndex - $span), 2 * $span + 1)->values();
    }

    /**
     * Max pain — the strike at which total option-buyer payout is smallest (writers
     * lose least). For each candidate K: Σ CE_OI(s<K)·(K−s) + Σ PE_OI(s>K)·(s−K).
     *
     * @param  Collection<int, ChainStrikeView>  $strikes
     */
    private function maxPain(Collection $strikes): ?float
    {
        if ($strikes->isEmpty()) {
            return null;
        }

        $best = null;
        $bestPain = INF;
        foreach ($strikes as $k) {
            $pain = 0.0;
            foreach ($strikes as $s) {
                if ($s->strike < $k->strike) {
                    $pain += $s->ceOi * ($k->strike - $s->strike);
                } elseif ($s->strike > $k->strike) {
                    $pain += $s->peOi * ($s->strike - $k->strike);
                }
            }
            if ($pain < $bestPain) {
                $bestPain = $pain;
                $best = $k->strike;
            }
        }

        return $best;
    }

    /**
     * Expected move = front-future LTP ± ATM straddle premium (CE_LTP + PE_LTP at ATM).
     *
     * @param  Collection<int, ChainStrikeView>  $strikes
     * @return array{0: ?float, 1: ?float}
     */
    private function expectedRange(Collection $strikes, ?float $atm, ?float $ref): array
    {
        if ($atm === null || $ref === null) {
            return [null, null];
        }

        $atmRow = $strikes->firstWhere('strike', $atm);
        if ($atmRow === null || $atmRow->ceLtp === null || $atmRow->peLtp === null) {
            return [null, null];
        }

        $straddle = $atmRow->ceLtp + $atmRow->peLtp;

        return [round($ref - $straddle, 2), round($ref + $straddle, 2)];
    }

    private function buildup(OptionChainCapture $latest, ?OptionChainCapture $open): ?OiBuildup
    {
        if ($open === null || $open->id === $latest->id
            || $latest->future_ref === null || $open->future_ref === null
            || $latest->future_oi === null || $open->future_oi === null) {
            return null;
        }

        return OiBuildup::classify(
            (float) $latest->future_ref - (float) $open->future_ref,
            (int) $latest->future_oi - (int) $open->future_oi,
        );
    }
}
