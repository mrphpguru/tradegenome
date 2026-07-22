<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\ChainGridRow;
use App\Domain\MarketData\DTOs\ChainGridView;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Support\Black76;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Builds the advanced option-chain grid (ChainGridView) for one underlying + expiry,
 * either live (latest capture) or historical (nearest capture ≤ a requested instant).
 * Read-only, derive-on-read — no writes, no cache. IV/Delta are Black-76 on the stored
 * future_ref + LTP with time-to-expiry measured from the capture instant, so a
 * historical snapshot reproduces the numbers it would have shown at capture time.
 */
final class OptionChainGridBuilder
{
    /** Indices first, then commodities, then single stocks — the rest alphabetical. */
    private const PRIORITY = [
        'NIFTY', 'BANKNIFTY', 'SENSEX', 'FINNIFTY', 'MIDCPNIFTY',
        'CRUDEOIL', 'NATURALGAS', 'GOLD', 'SILVER',
    ];

    private const IST = 'Asia/Kolkata';

    /** @return list<string> underlyings that have any capture, in a sensible order */
    public function underlyings(): array
    {
        $present = OptionChainCapture::query()->distinct()->pluck('underlying')->all();

        usort($present, function (string $a, string $b): int {
            $ia = array_search($a, self::PRIORITY, true);
            $ib = array_search($b, self::PRIORITY, true);
            $ia = $ia === false ? PHP_INT_MAX : $ia;
            $ib = $ib === false ? PHP_INT_MAX : $ib;

            return $ia === $ib ? strcmp($a, $b) : $ia <=> $ib;
        });

        return $present;
    }

    /**
     * Expiries offered as tabs for an underlying — those seen in captures on the most
     * recent trading day, nearest first.
     *
     * @return list<array{value:string, label:string}>
     */
    public function expiriesFor(string $underlying): array
    {
        $latest = OptionChainCapture::where('underlying', $underlying)->max('captured_at');
        if ($latest === null) {
            return [];
        }

        $since = CarbonImmutable::parse($latest)->subDay();

        return OptionChainCapture::where('underlying', $underlying)
            ->where('captured_at', '>=', $since)
            ->distinct()
            ->orderBy('expiry_date')
            ->pluck('expiry_date')
            ->map(fn ($d) => [
                'value' => CarbonImmutable::parse($d)->toDateString(),
                'label' => CarbonImmutable::parse($d)->format('j M'),
            ])
            ->all();
    }

    /**
     * @param  string  $band  '10' | '20' | 'all' — strikes each side of ATM to include
     * @param  string|null  $asOf  IST 'Y-m-d\TH:i' for a historical snapshot; null = live/latest
     */
    public function build(string $underlying, ?string $expiry, string $band = '10', ?string $asOf = null): ?ChainGridView
    {
        $expiry ??= $this->expiriesFor($underlying)[0]['value'] ?? null;
        if ($expiry === null) {
            return null;
        }

        $query = OptionChainCapture::with('strikes')
            ->where('underlying', $underlying)
            ->whereDate('expiry_date', $expiry);

        if ($asOf !== null && $asOf !== '') {
            $cut = CarbonImmutable::parse($asOf, self::IST)->utc();
            $query->where('captured_at', '<=', $cut->toDateTimeString());
        }

        $target = $query->orderByDesc('captured_at')->first();
        if ($target === null) {
            return null;
        }

        $open = OptionChainCapture::with('strikes')
            ->where('underlying', $underlying)
            ->whereDate('expiry_date', $expiry)
            ->whereDate('captured_at', $target->captured_at->toDateString())
            ->orderBy('captured_at')
            ->first();

        $hasRef = $open !== null && $open->id !== $target->id;
        $openByStrike = $hasRef
            ? $open->strikes->keyBy(fn ($s) => $this->key($s->strike))
            : collect();

        $capturedAt = CarbonImmutable::parse($target->captured_at);
        $expiryMoment = CarbonImmutable::parse($expiry.' 15:30', self::IST);
        $secs = $expiryMoment->getTimestamp() - $capturedAt->getTimestamp();
        $t = max(0.0, $secs / (365.0 * 86400.0));
        $daysToExpiry = (int) max(0, (int) ceil($secs / 86400.0));

        $spot = $target->future_ref !== null ? (float) $target->future_ref : null;
        $atm = $target->atm_strike !== null ? (float) $target->atm_strike : null;

        // Full derived row-set (all strikes) — PCR / max-pain / totals use this.
        $all = $target->strikes
            ->sortBy(fn ($s) => (float) $s->strike)
            ->map(fn ($s) => $this->row($s, $openByStrike->get($this->key($s->strike)), $spot, $atm, $t))
            ->values();

        $totalCeOi = (int) $all->sum('ceOi');
        $totalPeOi = (int) $all->sum('peOi');

        // Band window around ATM.
        $rows = $this->applyBand($all, $atm, $band);

        // Wall ranks (top 4 OI each side) within the displayed window.
        $rows = $this->rankWalls($rows);

        $atmRow = $all->firstWhere('isAtm', true);
        $atmIv = $atmRow ? $this->avg($atmRow->ceIv, $atmRow->peIv) : null;

        return new ChainGridView(
            underlying: $target->underlying,
            exchange: $target->exchange,
            expiry: $expiry,
            capturedAt: $capturedAt,
            referenceAt: $hasRef ? CarbonImmutable::parse($open->captured_at) : null,
            spot: $spot,
            atmStrike: $atm,
            atmIv: $atmIv,
            pcr: $totalCeOi > 0 ? $totalPeOi / $totalCeOi : null,
            maxPain: $this->maxPain($all),
            daysToExpiry: $daysToExpiry,
            totalCeOi: $totalCeOi,
            totalPeOi: $totalPeOi,
            rows: $rows,
        );
    }

    private function row($s, $prior, ?float $spot, ?float $atm, float $t): ChainGridRow
    {
        $strike = (float) $s->strike;
        $ceLtp = $s->ce_ltp !== null ? (float) $s->ce_ltp : null;
        $peLtp = $s->pe_ltp !== null ? (float) $s->pe_ltp : null;

        $ceIv = ($spot !== null && $ceLtp !== null) ? Black76::impliedVol($ceLtp, $spot, $strike, $t, true) : null;
        $peIv = ($spot !== null && $peLtp !== null) ? Black76::impliedVol($peLtp, $spot, $strike, $t, false) : null;

        return new ChainGridRow(
            strike: $strike,
            isAtm: $atm !== null && abs($strike - $atm) < 1e-6,
            ceItm: $spot !== null && $strike < $spot,
            peItm: $spot !== null && $strike > $spot,
            ceOi: (int) $s->ce_oi,
            ceOiChangePct: $this->pct($prior?->ce_oi, $s->ce_oi),
            ceVolume: (int) $s->ce_volume,
            ceLtp: $ceLtp,
            ceLtpChangePct: $this->pct($prior?->ce_ltp, $s->ce_ltp),
            ceIv: $ceIv,
            ceDelta: $spot !== null ? Black76::delta($spot, $strike, $t, $ceIv, true) : null,
            ceOiRank: null,
            peOi: (int) $s->pe_oi,
            peOiChangePct: $this->pct($prior?->pe_oi, $s->pe_oi),
            peVolume: (int) $s->pe_volume,
            peLtp: $peLtp,
            peLtpChangePct: $this->pct($prior?->pe_ltp, $s->pe_ltp),
            peIv: $peIv,
            peDelta: $spot !== null ? Black76::delta($spot, $strike, $t, $peIv, false) : null,
            peOiRank: null,
            pcr: (int) $s->ce_oi > 0 ? (int) $s->pe_oi / (int) $s->ce_oi : null,
        );
    }

    /** @param Collection<int, ChainGridRow> $all */
    private function applyBand(Collection $all, ?float $atm, string $band): Collection
    {
        if ($band === 'all' || $atm === null) {
            return $all;
        }
        $n = (int) $band;
        if ($n <= 0) {
            return $all;
        }

        $idx = $all->search(fn (ChainGridRow $r) => $r->isAtm);
        if ($idx === false) {
            // No exact ATM row — center on the nearest strike.
            $idx = $all->reduce(function ($carry, $r, $i) use ($all, $atm) {
                $best = $all[$carry];

                return abs($r->strike - $atm) < abs($best->strike - $atm) ? $i : $carry;
            }, 0);
        }

        $start = max(0, $idx - $n);

        return $all->slice($start, $n * 2 + 1)->values();
    }

    /**
     * Tag the top-4 OI strikes on each side with a 1..4 wall rank.
     *
     * @param  Collection<int, ChainGridRow>  $rows
     * @return Collection<int, ChainGridRow>
     */
    private function rankWalls(Collection $rows): Collection
    {
        $ceRank = $this->rankMap($rows, 'ceOi');
        $peRank = $this->rankMap($rows, 'peOi');

        return $rows->map(fn (ChainGridRow $r) => new ChainGridRow(
            strike: $r->strike, isAtm: $r->isAtm, ceItm: $r->ceItm, peItm: $r->peItm,
            ceOi: $r->ceOi, ceOiChangePct: $r->ceOiChangePct, ceVolume: $r->ceVolume,
            ceLtp: $r->ceLtp, ceLtpChangePct: $r->ceLtpChangePct, ceIv: $r->ceIv, ceDelta: $r->ceDelta,
            ceOiRank: $ceRank[$this->key($r->strike)] ?? null,
            peOi: $r->peOi, peOiChangePct: $r->peOiChangePct, peVolume: $r->peVolume,
            peLtp: $r->peLtp, peLtpChangePct: $r->peLtpChangePct, peIv: $r->peIv, peDelta: $r->peDelta,
            peOiRank: $peRank[$this->key($r->strike)] ?? null,
            pcr: $r->pcr,
        ))->values();
    }

    /**
     * @param  Collection<int, ChainGridRow>  $rows
     * @return array<string, int>  strike-key => rank (1..4)
     */
    private function rankMap(Collection $rows, string $field): array
    {
        $top = $rows->sortByDesc($field)->take(4)->values();
        $map = [];
        foreach ($top as $i => $r) {
            if ($r->{$field} > 0) {
                $map[$this->key($r->strike)] = $i + 1;
            }
        }

        return $map;
    }

    /** @param Collection<int, ChainGridRow> $rows */
    private function maxPain(Collection $rows): ?float
    {
        if ($rows->isEmpty()) {
            return null;
        }

        $strikes = $rows->pluck('strike');
        $best = null;
        $bestPain = null;

        foreach ($strikes as $s) {
            $pain = 0.0;
            foreach ($rows as $r) {
                $pain += $r->ceOi * max(0.0, $s - $r->strike);
                $pain += $r->peOi * max(0.0, $r->strike - $s);
            }
            if ($bestPain === null || $pain < $bestPain) {
                $bestPain = $pain;
                $best = $s;
            }
        }

        return $best;
    }

    private function pct($from, $to): ?float
    {
        $from = $from !== null ? (float) $from : null;
        $to = $to !== null ? (float) $to : null;
        if ($from === null || $to === null || abs($from) < 1e-9) {
            return null;
        }

        return ($to - $from) / $from * 100.0;
    }

    private function avg(?float $a, ?float $b): ?float
    {
        $vals = array_values(array_filter([$a, $b], fn ($v) => $v !== null));

        return $vals === [] ? null : array_sum($vals) / count($vals);
    }

    private function key($strike): string
    {
        return (string) (float) $strike;
    }
}
