<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\OptionChainHistory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Component;

/**
 * Historical PCR + max-pain explorer over the EOD option-chain archive (MD-2). Lets a
 * trader pick an underlying + range and read how PCR and the max-pain "pin" tracked
 * price across expiry cycles — derive-on-read, server-rendered SVG (no JS charting).
 */
class OptionHistory extends Component
{
    public string $underlying = 'NIFTY';
    public string $range = '3M';

    private const RANGES = ['1M' => 30, '3M' => 90, '6M' => 180, '1Y' => 365];
    private const CHART_W = 1000;

    public function setUnderlying(string $u): void
    {
        $this->underlying = $u;
    }

    public function setRange(string $r): void
    {
        if (isset(self::RANGES[$r])) {
            $this->range = $r;
        }
    }

    public function render(OptionChainHistory $history)
    {
        $underlyings = $history->availableUnderlyings();
        if ($underlyings->isNotEmpty() && ! $underlyings->contains($this->underlying)) {
            $this->underlying = (string) $underlyings->first();
        }

        $to = CarbonImmutable::now();
        $from = $to->subDays(self::RANGES[$this->range] ?? 90);
        $series = $underlyings->isEmpty() ? collect() : $history->series($this->underlying, $from, $to);

        return view('livewire.market.option-history', [
            'underlyings' => $underlyings,
            'series' => $series->reverse()->values(), // table: newest first
            'summary' => $this->summary($series),
            'priceChart' => $this->priceChart($series),
            'pcrChart' => $this->pcrChart($series),
        ]);
    }

    /** @param Collection<int, \App\Domain\MarketData\DTOs\ChainHistoryPoint> $series */
    private function summary(Collection $series): array
    {
        $pcrs = $series->map(fn ($p) => $p->pcrFull)->filter();
        $withGap = $series->filter(fn ($p) => $p->maxPainGapPct() !== null);
        $pinAbove = $withGap->filter(fn ($p) => $p->maxPainGapPct() > 0)->count();

        return [
            'last' => $series->last(),
            'days' => $series->count(),
            'pcrAvg' => $pcrs->count() ? round($pcrs->avg(), 2) : null,
            'pcrMin' => $pcrs->min(),
            'pcrMax' => $pcrs->max(),
            'pinAbovePct' => $withGap->count() ? (int) round($pinAbove / $withGap->count() * 100) : null,
        ];
    }

    /** Shared-scale price vs max-pain line chart. */
    private function priceChart(Collection $series): ?array
    {
        $values = $series->flatMap(fn ($p) => array_filter([$p->futureRef, $p->maxPain], fn ($v) => $v !== null));
        if ($values->count() < 2) {
            return null;
        }

        [$min, $max] = $this->bounds($values->min(), $values->max());
        $h = 220;

        return [
            'w' => self::CHART_W, 'h' => $h,
            'price' => $this->polyline($series, fn ($p) => $p->futureRef, $min, $max, $h),
            'maxpain' => $this->polyline($series, fn ($p) => $p->maxPain, $min, $max, $h),
            'yticks' => $this->yTicks($min, $max, 4, $h),
            'xlabels' => $this->xLabels($series),
        ];
    }

    /** PCR line chart with a 1.0 baseline (the put/call balance point). */
    private function pcrChart(Collection $series): ?array
    {
        $values = $series->map(fn ($p) => $p->pcrFull)->filter();
        if ($values->count() < 2) {
            return null;
        }

        $min = min($values->min(), 0.8);
        $max = max($values->max(), 1.2);
        $h = 140;
        $span = ($max - $min) ?: 1;

        return [
            'w' => self::CHART_W, 'h' => $h,
            'full' => $this->polyline($series, fn ($p) => $p->pcrFull, $min, $max, $h),
            'band' => $this->polyline($series, fn ($p) => $p->pcrBand, $min, $max, $h),
            'oneY' => round($h - ((1.0 - $min) / $span) * $h, 1),
            'min' => $min, 'max' => $max,
            'xlabels' => $this->xLabels($series),
        ];
    }

    /** @param Collection<int, \App\Domain\MarketData\DTOs\ChainHistoryPoint> $series */
    private function polyline(Collection $series, callable $val, float $min, float $max, float $h): string
    {
        $n = $series->count();
        if ($n < 2) {
            return '';
        }
        $span = ($max - $min) ?: 1;

        $points = [];
        foreach ($series->values() as $i => $p) {
            $v = $val($p);
            if ($v === null) {
                continue;
            }
            $x = round($i / ($n - 1) * self::CHART_W, 1);
            $y = round($h - (($v - $min) / $span) * $h, 1);
            $points[] = "{$x},{$y}";
        }

        return implode(' ', $points);
    }

    /** @return array{0: float, 1: float} padded [min, max] */
    private function bounds(float $min, float $max): array
    {
        $pad = ($max - $min) * 0.08 ?: max(1, $max * 0.01);

        return [$min - $pad, $max + $pad];
    }

    private function yTicks(float $min, float $max, int $count, float $h): array
    {
        $ticks = [];
        for ($i = 0; $i <= $count; $i++) {
            $ticks[] = [
                'v' => $min + ($max - $min) * $i / $count,
                'y' => round($h - ($i / $count) * $h, 1),
            ];
        }

        return $ticks;
    }

    /** @param Collection<int, \App\Domain\MarketData\DTOs\ChainHistoryPoint> $series */
    private function xLabels(Collection $series): array
    {
        $n = $series->count();
        if ($n === 0) {
            return [];
        }

        $out = [];
        foreach (array_unique([0, intdiv($n - 1, 2), $n - 1]) as $i) {
            $out[] = [
                'x' => round($i / max(1, $n - 1) * self::CHART_W, 1),
                'label' => CarbonImmutable::parse($series->values()[$i]->date)->format('d M'),
            ];
        }

        return $out;
    }
}
