<?php

namespace App\Domain\Validation\Indicators;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\StrategyCompiler\Blocks\MarkMath;
use App\Domain\Validation\Strategy\IndicatorSpec;
use InvalidArgumentException;

/**
 * Indicator series over a candle window for the old Backtest workspace (Validation context, Phase A2), index-aligned to
 * the bars with null until the value is used. The maths and the warm-up are the Mark Library's (MarkMath, config/
 * marks.json; owner 24 Dec 2026: one library everywhere, Wilder the one ATR), never a copy here. VWAP restarts each
 * calendar day.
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
            'ema'  => MarkMath::warmed(MarkMath::ema($this->input($spec->input, $bars), $p = $this->period($spec)), 'ema', $p),
            'sma'  => MarkMath::warmed(MarkMath::sma($this->input($spec->input, $bars), $p = $this->period($spec)), 'sma', $p),
            'rsi'  => MarkMath::warmed(MarkMath::rsi($this->input($spec->input, $bars), $p = $this->period($spec)), 'rsi', $p),
            'vwap' => $this->vwap($bars),
            'atr'  => MarkMath::warmed($this->atr($bars, $p = $this->period($spec)), 'atr', $p),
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

    private function closes(array $bars): array
    {
        return array_map(fn (Bar $b) => $b->close, $bars);
    }

    /** Session VWAP from the library; the session is the bar's calendar day (as this workspace always did). */
    private function vwap(array $bars): array
    {
        return MarkMath::vwap(array_map(fn (Bar $b) => $b->high, $bars), array_map(fn (Bar $b) => $b->low, $bars),
            $this->closes($bars), array_map(fn (Bar $b) => (float) ($b->volume ?? 0), $bars),
            array_map(fn (Bar $b) => $b->ts->toDateString(), $bars));
    }

    /** Wilder ATR from the library. */
    private function atr(array $bars, int $period): array
    {
        return MarkMath::atr(array_map(fn (Bar $b) => $b->high, $bars), array_map(fn (Bar $b) => $b->low, $bars),
            $this->closes($bars), $period);
    }

    private function period(IndicatorSpec $spec): int
    {
        if ($spec->period === null || $spec->period < 1) {
            throw new InvalidArgumentException("Indicator [{$spec->fn}] requires a positive period.");
        }

        return $spec->period;
    }
}
