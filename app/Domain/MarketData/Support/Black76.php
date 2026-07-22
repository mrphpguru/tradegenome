<?php

namespace App\Domain\MarketData\Support;

/**
 * Black-76 option model on FUTURES (forward-priced), used to derive implied
 * volatility and delta from a stored option-chain capture.
 *
 * Self-contained per snapshot: every input (option price, forward, strike,
 * time-to-expiry) is frozen in the capture row, so a historical capture yields the
 * same IV/delta it would have produced at capture time. The forward already encodes
 * carry + dividends, so no spot/rate/dividend guesswork is needed — the model is
 * rate-free. Delta follows the broker convention (forward delta N(d1)), undiscounted.
 *
 * Time-to-expiry MUST be computed from captured_at, never now(), or historical rows
 * go wrong (negative t for expired contracts). The caller owns that.
 */
final class Black76
{
    private const SQRT_2PI = 2.5066282746310002;

    /** Standard normal CDF (Abramowitz-Stegun 7.1.26, ~1e-7 accuracy). */
    public static function normCdf(float $x): float
    {
        $t = 1.0 / (1.0 + 0.2316419 * abs($x));
        $d = 0.3989422804014327 * exp(-$x * $x / 2.0);
        $p = $d * $t * (0.319381530 + $t * (-0.356563782 + $t * (1.781477937 + $t * (-1.821255978 + $t * 1.330274429))));

        return $x >= 0 ? 1.0 - $p : $p;
    }

    private static function normPdf(float $x): float
    {
        return exp(-$x * $x / 2.0) / self::SQRT_2PI;
    }

    private static function d1(float $f, float $k, float $t, float $vol): float
    {
        return (log($f / $k) + 0.5 * $vol * $vol * $t) / ($vol * sqrt($t));
    }

    /** Undiscounted Black-76 premium (forward value) for a call/put. */
    public static function price(float $f, float $k, float $t, float $vol, bool $isCall): float
    {
        if ($t <= 0 || $vol <= 0) {
            return max(0.0, $isCall ? $f - $k : $k - $f);
        }
        $d1 = self::d1($f, $k, $t, $vol);
        $d2 = $d1 - $vol * sqrt($t);

        return $isCall
            ? $f * self::normCdf($d1) - $k * self::normCdf($d2)
            : $k * self::normCdf(-$d2) - $f * self::normCdf(-$d1);
    }

    /**
     * Implied volatility (annualised) from an observed option price.
     *
     * Returns null when the price is at/below intrinsic (no time value → IV
     * undefined), expiry has passed, or the solve can't be bracketed — the deep-ITM /
     * illiquid wings where a stale LTP carries no usable vol signal. Newton-Raphson
     * seeded at 20%, with a bisection fallback over [0.01%, 500%].
     */
    public static function impliedVol(float $price, float $f, float $k, float $t, bool $isCall): ?float
    {
        if ($price <= 0.0 || $t <= 0.0 || $f <= 0.0 || $k <= 0.0) {
            return null;
        }
        $intrinsic = max(0.0, $isCall ? $f - $k : $k - $f);
        if ($price <= $intrinsic + 1e-6) {
            return null;
        }

        $lo = 1e-4;
        $hi = 5.0;
        $vol = 0.20;

        for ($i = 0; $i < 60; $i++) {
            $diff = self::price($f, $k, $t, $vol, $isCall) - $price;
            if (abs($diff) < 1e-4) {
                return $vol;
            }
            $vega = $f * self::normPdf(self::d1($f, $k, $t, $vol)) * sqrt($t);
            if ($vega < 1e-8) {
                break;
            }
            $next = $vol - $diff / $vega;
            if (is_nan($next) || $next <= $lo || $next >= $hi) {
                break;
            }
            $vol = $next;
        }

        // Bisection fallback.
        $flo = self::price($f, $k, $t, $lo, $isCall) - $price;
        $fhi = self::price($f, $k, $t, $hi, $isCall) - $price;
        if ($flo * $fhi > 0) {
            return null;
        }
        for ($i = 0; $i < 100; $i++) {
            $mid = 0.5 * ($lo + $hi);
            $fmid = self::price($f, $k, $t, $mid, $isCall) - $price;
            if (abs($fmid) < 1e-4) {
                return $mid;
            }
            if ($flo * $fmid < 0) {
                $hi = $mid;
            } else {
                $lo = $mid;
                $flo = $fmid;
            }
        }

        return 0.5 * ($lo + $hi);
    }

    /**
     * Forward delta (broker convention). CE in (0,1), PE in (-1,0). When vol is
     * unavailable (null) but expiry has passed, falls back to the intrinsic sign;
     * otherwise returns null.
     */
    public static function delta(float $f, float $k, float $t, ?float $vol, bool $isCall): ?float
    {
        if ($t <= 0) {
            $itm = $isCall ? $f > $k : $f < $k;

            return $itm ? ($isCall ? 1.0 : -1.0) : 0.0;
        }
        if ($vol === null || $vol <= 0) {
            return null;
        }
        $d1 = self::d1($f, $k, $t, $vol);

        return $isCall ? self::normCdf($d1) : self::normCdf($d1) - 1.0;
    }
}
