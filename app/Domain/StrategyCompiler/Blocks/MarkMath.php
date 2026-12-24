<?php

namespace App\Domain\StrategyCompiler\Blocks;

/**
 * The Mark Library's indicator maths for Laravel (config/marks.json family 'indicator', THUMB RULE SC-1 R18, owner
 * 24 Dec 2026: "add most imp indicator to our library to use everywhere"). The same maths as Sentinel's
 * bots/tradegenome_sentinel/marks/indicators.py; bots/tradegenome_sentinel/tests/test_sentinel_mark_math.py compares the two so
 * they stay equal. Every series is index-aligned to its input with null until it can be computed; warmed() applies the
 * catalog's warm-up (warmup_periods × period) that every rule and chart uses. Never write a second copy of these.
 */
final class MarkMath
{
    /** @return array<int, float|null> */
    public static function ema(array $values, int $n): array
    {
        $m = count($values);
        $out = array_fill(0, $m, null);
        if ($m < $n) {
            return $out;
        }
        $a = 2 / ($n + 1);
        $v = array_sum(array_slice($values, 0, $n)) / $n;
        $out[$n - 1] = $v;
        for ($i = $n; $i < $m; $i++) {
            $v = $a * $values[$i] + (1 - $a) * $v;
            $out[$i] = $v;
        }

        return $out;
    }

    /** @return array<int, float|null> */
    public static function sma(array $values, int $n): array
    {
        $m = count($values);
        $out = array_fill(0, $m, null);
        $run = 0.0;
        for ($i = 0; $i < $m; $i++) {
            $run += $values[$i];
            if ($i >= $n) {
                $run -= $values[$i - $n];
            }
            if ($i >= $n - 1) {
                $out[$i] = $run / $n;
            }
        }

        return $out;
    }

    /** Wilder RSI seeded by the first change (as pandas ewm(adjust=False)); 100 when there has been no fall. */
    public static function rsi(array $closes, int $n = 14): array
    {
        $m = count($closes);
        $out = array_fill(0, $m, null);
        $up = $dn = null;
        for ($i = 1; $i < $m; $i++) {
            $d = $closes[$i] - $closes[$i - 1];
            $u = max($d, 0.0);
            $w = max(-$d, 0.0);
            $up = $up === null ? $u : $up + ($u - $up) / $n;
            $dn = $dn === null ? $w : $dn + ($w - $dn) / $n;
            $out[$i] = $dn == 0 ? 100.0 : 100 - 100 / (1 + $up / $dn);
        }

        return $out;
    }

    /** Wilder's moving average (alpha 1/n) seeded by the mean of the first n values that exist. */
    public static function rma(array $values, int $n): array
    {
        $m = count($values);
        $out = array_fill(0, $m, null);
        $first = null;
        foreach ($values as $i => $v) {
            if ($v !== null) {
                $first = $i;
                break;
            }
        }
        if ($first === null || $m - $first < $n) {
            return $out;
        }
        $v = array_sum(array_slice($values, $first, $n)) / $n;
        $out[$first + $n - 1] = $v;
        for ($i = $first + $n; $i < $m; $i++) {
            $v = $v + ($values[$i] - $v) / $n;
            $out[$i] = $v;
        }

        return $out;
    }

    /** @return float[] high − low for the first candle, then the largest of high − low and the gaps to the previous close */
    public static function trueRange(array $highs, array $lows, array $closes): array
    {
        $out = [];
        foreach ($closes as $i => $c) {
            $out[$i] = $i === 0 ? $highs[0] - $lows[0]
                : max($highs[$i] - $lows[$i], abs($highs[$i] - $closes[$i - 1]), abs($lows[$i] - $closes[$i - 1]));
        }

        return $out;
    }

    /** Wilder ATR (owner 24 Dec 2026: the one ATR). */
    public static function atr(array $highs, array $lows, array $closes, int $n = 14): array
    {
        return self::rma(self::trueRange($highs, $lows, $closes), $n);
    }

    /** Session VWAP of (h + l + c) / 3, restarting when the caller's session key changes. */
    public static function vwap(array $highs, array $lows, array $closes, array $volumes, array $sessions): array
    {
        $out = [];
        $pv = $vol = 0.0;
        $cur = new \stdClass;
        foreach ($closes as $i => $c) {
            if ($sessions[$i] !== $cur) {
                $pv = $vol = 0.0;
                $cur = $sessions[$i];
            }
            $tp = ($highs[$i] + $lows[$i] + $c) / 3;
            $pv += $tp * $volumes[$i];
            $vol += $volumes[$i];
            $out[$i] = $vol > 0 ? $pv / $vol : $tp;
        }

        return $out;
    }

    /** @return array<int, array{0: float, 1: float, 2: float}|null> [line, signal, histogram] */
    public static function macd(array $closes, int $fast = 12, int $slow = 26, int $signal = 9): array
    {
        $f = self::ema($closes, $fast);
        $s = self::ema($closes, $slow);
        $line = [];
        foreach ($closes as $i => $_) {
            $line[$i] = $f[$i] !== null && $s[$i] !== null ? $f[$i] - $s[$i] : null;
        }
        $start = count($line);
        foreach ($line as $i => $v) {
            if ($v !== null) {
                $start = $i;
                break;
            }
        }
        $sig = array_merge(array_fill(0, $start, null), self::ema(array_slice($line, $start), $signal));
        $out = [];
        foreach ($line as $i => $v) {
            $out[$i] = $v !== null && $sig[$i] !== null ? [$v, $sig[$i], $v - $sig[$i]] : null;
        }

        return $out;
    }

    /** @return array<int, array{0: float, 1: float, 2: float}|null> [lower, middle, upper], population standard deviation */
    public static function bollinger(array $closes, int $n = 20, float $k = 2.0): array
    {
        $out = [];
        foreach (self::sma($closes, $n) as $i => $mid) {
            if ($mid === null) {
                $out[$i] = null;

                continue;
            }
            $ss = 0.0;
            foreach (array_slice($closes, $i - $n + 1, $n) as $x) {
                $ss += ($x - $mid) ** 2;
            }
            $sd = sqrt($ss / $n);
            $out[$i] = [$mid - $k * $sd, $mid, $mid + $k * $sd];
        }

        return $out;
    }

    /** @return array<int, array{0: float, 1: int}|null> [line, direction +1 up / −1 down] on the Wilder ATR */
    public static function supertrend(array $highs, array $lows, array $closes, int $n = 10, float $mult = 3.0): array
    {
        $a = self::atr($highs, $lows, $closes, $n);
        $out = [];
        $up1 = $dn1 = null;
        $d = 1;
        foreach ($closes as $i => $c) {
            if ($a[$i] === null) {
                $out[$i] = null;

                continue;
            }
            $mid = ($highs[$i] + $lows[$i]) / 2;
            $up = $mid - $mult * $a[$i];
            $dn = $mid + $mult * $a[$i];
            if ($up1 !== null) {
                $up = $closes[$i - 1] > $up1 ? max($up, $up1) : $up;
                $dn = $closes[$i - 1] < $dn1 ? min($dn, $dn1) : $dn;
                $d = $d === -1 && $c > $dn1 ? 1 : ($d === 1 && $c < $up1 ? -1 : $d);
            }
            $out[$i] = [$d === 1 ? $up : $dn, $d];
            $up1 = $up;
            $dn1 = $dn;
        }

        return $out;
    }

    /** @return array<int, array{0: float, 1: float, 2: float}|null> [+DI, −DI, ADX], Wilder */
    public static function adx(array $highs, array $lows, array $closes, int $n = 14): array
    {
        $m = count($closes);
        if ($m < 2) {
            return array_fill(0, $m, null);
        }
        $pdm = $ndm = $tr = [null];
        $trs = self::trueRange($highs, $lows, $closes);
        for ($i = 1; $i < $m; $i++) {
            $upMove = $highs[$i] - $highs[$i - 1];
            $downMove = $lows[$i - 1] - $lows[$i];
            $pdm[$i] = $upMove > $downMove ? max($upMove, 0.0) : 0.0;
            $ndm[$i] = $downMove > $upMove ? max($downMove, 0.0) : 0.0;
            $tr[$i] = $trs[$i];
        }
        $sp = self::rma($pdm, $n);
        $sn = self::rma($ndm, $n);
        $st = self::rma($tr, $n);
        $pdi = $ndi = $dx = [];
        for ($i = 0; $i < $m; $i++) {
            $pdi[$i] = $sp[$i] !== null && $st[$i] ? 100 * $sp[$i] / $st[$i] : null;
            $ndi[$i] = $sn[$i] !== null && $st[$i] ? 100 * $sn[$i] / $st[$i] : null;
            $dx[$i] = $pdi[$i] !== null && $ndi[$i] !== null
                ? (($pdi[$i] + $ndi[$i]) ? 100 * abs($pdi[$i] - $ndi[$i]) / ($pdi[$i] + $ndi[$i]) : 0.0) : null;
        }
        $ax = self::rma($dx, $n);
        $out = [];
        for ($i = 0; $i < $m; $i++) {
            $out[$i] = $ax[$i] !== null ? [$pdi[$i], $ndi[$i], $ax[$i]] : null;
        }

        return $out;
    }

    /** Candles of history before a value of this mark (period n) is used: the catalog's warmup_periods × n. */
    public static function warm(string $mark, int $n): int
    {
        return (int) (MarkCatalog::entry($mark)['settings']['warmup_periods'] ?? 1) * $n;
    }

    /** Any library series with null until warm($mark, $n) candles have been seen. */
    public static function warmed(array $values, string $mark, int $n): array
    {
        $w = self::warm($mark, $n);
        foreach ($values as $i => $_) {
            if ($i < $w - 1) {
                $values[$i] = null;
            }
        }

        return $values;
    }
}
