<?php

namespace App\Domain\Validation\Indicators;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\Strategy\IndicatorSpec;
use InvalidArgumentException;

/**
 * Computes technical-indicator series over a candle window (Validation context, Phase A2).
 * Pure + deterministic; returns arrays index-aligned to the bars, with null during warmup
 * (so a strategy can't act before an indicator is valid — e.g. EMA50 needs 50 bars). VWAP is
 * session-anchored (resets each calendar day) for intraday correctness; RSI/ATR use Wilder
 * smoothing. The foundation under the Signal Explorer and (later) the StrategyEvaluator.
 */
final class IndicatorEngine
{
    /**
     * @param  Bar[]  $bars
     * @return array<int, float|null>  aligned to $bars
     */
    public function compute(IndicatorSpec $spec, array $bars): array
    {
        return match ($spec->fn) {
            'ema'  => $this->ema($this->input($spec->input, $bars), $this->period($spec)),
            'sma'  => $this->sma($this->input($spec->input, $bars), $this->period($spec)),
            'rsi'  => $this->rsi($this->input($spec->input, $bars), $this->period($spec)),
            'vwap' => $this->vwap($bars),
            'atr'  => $this->atr($bars, $this->period($spec)),
            default => throw new InvalidArgumentException("Unknown indicator [{$spec->fn}]."),
        };
    }

    /** @return float[] */
    public function input(string $field, array $bars): array
    {
        return array_map(fn (Bar $b) => match ($field) {
            'open'   => $b->open,
            'high'   => $b->high,
            'low'    => $b->low,
            'volume' => (float) ($b->volume ?? 0),
            default  => $b->close,
        }, $bars);
    }

    /** @return array<int, float|null> */
    private function ema(array $values, int $period): array
    {
        $n = count($values);
        $out = array_fill(0, $n, null);
        if ($n < $period) {
            return $out;
        }
        $seed = array_sum(array_slice($values, 0, $period)) / $period; // SMA seed
        $out[$period - 1] = $seed;
        $k = 2 / ($period + 1);
        for ($i = $period; $i < $n; $i++) {
            $out[$i] = $values[$i] * $k + $out[$i - 1] * (1 - $k);
        }

        return $out;
    }

    /** @return array<int, float|null> */
    private function sma(array $values, int $period): array
    {
        $n = count($values);
        $out = array_fill(0, $n, null);
        for ($i = $period - 1; $i < $n; $i++) {
            $out[$i] = array_sum(array_slice($values, $i - $period + 1, $period)) / $period;
        }

        return $out;
    }

    /** Wilder RSI. @return array<int, float|null> */
    private function rsi(array $values, int $period): array
    {
        $n = count($values);
        $out = array_fill(0, $n, null);
        if ($n <= $period) {
            return $out;
        }
        $gain = 0.0;
        $loss = 0.0;
        for ($i = 1; $i <= $period; $i++) {
            $delta = $values[$i] - $values[$i - 1];
            $gain += max($delta, 0);
            $loss += max(-$delta, 0);
        }
        $avgGain = $gain / $period;
        $avgLoss = $loss / $period;
        $out[$period] = $this->rsiValue($avgGain, $avgLoss);
        for ($i = $period + 1; $i < $n; $i++) {
            $delta = $values[$i] - $values[$i - 1];
            $avgGain = ($avgGain * ($period - 1) + max($delta, 0)) / $period;
            $avgLoss = ($avgLoss * ($period - 1) + max(-$delta, 0)) / $period;
            $out[$i] = $this->rsiValue($avgGain, $avgLoss);
        }

        return $out;
    }

    private function rsiValue(float $avgGain, float $avgLoss): float
    {
        if ($avgLoss == 0.0) {
            return 100.0;
        }

        return 100 - 100 / (1 + $avgGain / $avgLoss);
    }

    /** Session-anchored VWAP (resets each calendar day). @param Bar[] $bars @return array<int, float|null> */
    private function vwap(array $bars): array
    {
        $out = [];
        $cumPv = 0.0;
        $cumV = 0.0;
        $day = null;
        foreach ($bars as $i => $bar) {
            $barDay = $bar->ts->toDateString();
            if ($barDay !== $day) {
                $cumPv = 0.0;
                $cumV = 0.0;
                $day = $barDay;
            }
            $typical = ($bar->high + $bar->low + $bar->close) / 3;
            $volume = (float) ($bar->volume ?? 0);
            $cumPv += $typical * $volume;
            $cumV += $volume;
            $out[$i] = $cumV > 0 ? $cumPv / $cumV : $typical;
        }

        return $out;
    }

    /** Wilder ATR. @param Bar[] $bars @return array<int, float|null> */
    private function atr(array $bars, int $period): array
    {
        $n = count($bars);
        $out = array_fill(0, $n, null);
        if ($n <= $period) {
            return $out;
        }
        $tr = [];
        $tr[0] = $bars[0]->high - $bars[0]->low;
        for ($i = 1; $i < $n; $i++) {
            $prevClose = $bars[$i - 1]->close;
            $tr[$i] = max($bars[$i]->high - $bars[$i]->low, abs($bars[$i]->high - $prevClose), abs($bars[$i]->low - $prevClose));
        }
        $atr = array_sum(array_slice($tr, 1, $period)) / $period;
        $out[$period] = $atr;
        for ($i = $period + 1; $i < $n; $i++) {
            $atr = ($atr * ($period - 1) + $tr[$i]) / $period;
            $out[$i] = $atr;
        }

        return $out;
    }

    private function period(IndicatorSpec $spec): int
    {
        if ($spec->period === null || $spec->period < 1) {
            throw new InvalidArgumentException("Indicator [{$spec->fn}] requires a positive period.");
        }

        return $spec->period;
    }
}
