<?php

namespace App\Domain\Dataset\Services;

use App\Domain\Dataset\DTOs\Bar;

/**
 * Builds any intraday timeframe from a 1-minute base by aggregation — so 1-min is the single
 * stored source of truth and 2/3/4/5/15/… min are derived on read (never fetched or stored
 * separately, which is also the only way to get intervals the broker doesn't serve, e.g. 2-min).
 *
 * Session-aligned: bars are grouped per trading day from that day's first bar, so the 09:15 NSE
 * open anchors every bucket regardless of N. OHLC = first open / max high / min low / last close;
 * volume sums; OI takes the group's last value. Pure + deterministic.
 */
final class CandleResampler
{
    /**
     * @param  Bar[]  $base   1-minute bars, ascending by ts
     * @param  int  $minutes  target bar length (number of 1-min bars per output bar)
     * @return Bar[]
     */
    public function resample(array $base, int $minutes): array
    {
        if ($minutes <= 1 || $base === []) {
            return $base;
        }

        $byDay = [];
        foreach ($base as $bar) {
            $byDay[$bar->ts->toDateString()][] = $bar;
        }

        $out = [];
        foreach ($byDay as $bars) {
            foreach (array_chunk($bars, $minutes) as $group) {
                $out[] = $this->aggregate($group);
            }
        }

        return $out;
    }

    /** @param  Bar[]  $group */
    private function aggregate(array $group): Bar
    {
        $last = $group[count($group) - 1];
        $volumes = array_values(array_filter(array_map(fn (Bar $b) => $b->volume, $group), fn ($v) => $v !== null));

        return new Bar(
            ts: $group[0]->ts,
            open: $group[0]->open,
            high: max(array_map(fn (Bar $b) => $b->high, $group)),
            low: min(array_map(fn (Bar $b) => $b->low, $group)),
            close: $last->close,
            volume: $volumes === [] ? null : array_sum($volumes),
            oi: $last->oi,
        );
    }
}
