<?php

namespace App\Domain\MarketData\Greeks;

/**
 * Black-76 (Black 1976) — pricing + greeks for European options ON FUTURES. We use the
 * front-future price F (not spot) as the underlying because MCX commodity options are
 * literally options-on-futures, and for NSE/BSE index options the captured future is the
 * cleanest forward proxy at the capture instant (no spot + cost-of-carry guess needed).
 *
 * All math is in RAW conventional units: sigma and r are decimals (0.18 = 18%), T in years.
 * Returned greeks are the textbook (Haug) forms — vega per 1.00 of vol, theta per year, rho
 * per 1.00 of rate. The caller converts to display units (per 1% vol, per calendar day).
 */
final class Black76
{
    /** Standard-normal PDF. */
    public static function pdf(float $x): float
    {
        return exp(-0.5 * $x * $x) / sqrt(2.0 * M_PI);
    }

    /** Standard-normal CDF (Zelen & Severo 26.2.17 rational approx, abs error < 7.5e-8). */
    public static function cdf(float $x): float
    {
        if ($x < 0.0) {
            return 1.0 - self::cdf(-$x);
        }
        $t = 1.0 / (1.0 + 0.2316419 * $x);
        $poly = $t * (0.319381530
            + $t * (-0.356563782
            + $t * (1.781477937
            + $t * (-1.821255978
            + $t * 1.330274429))));

        return 1.0 - self::pdf($x) * $poly;
    }

    /**
     * Price + greeks for one option leg.
     *
     * @param  'CE'|'PE'  $type
     * @return array{price: float, delta: float, gamma: float, vega: float, theta: float, rho: float}
     */
    public static function metrics(string $type, float $f, float $k, float $t, float $r, float $sigma): array
    {
        $sqrtT = sqrt($t);
        $disc = exp(-$r * $t);
        $vol = $sigma * $sqrtT;

        $d1 = (log($f / $k) + 0.5 * $sigma * $sigma * $t) / $vol;
        $d2 = $d1 - $vol;

        $nd1 = self::cdf($d1);
        $nd2 = self::cdf($d2);
        $pdfD1 = self::pdf($d1);

        $isCall = $type === 'CE';

        $price = $isCall
            ? $disc * ($f * $nd1 - $k * $nd2)
            : $disc * ($k * self::cdf(-$d2) - $f * self::cdf(-$d1));

        $delta = $isCall ? $disc * $nd1 : -$disc * self::cdf(-$d1);
        $gamma = $disc * $pdfD1 / ($f * $vol);
        $vega = $f * $disc * $pdfD1 * $sqrtT;          // per 1.00 vol
        $decay = -$f * $disc * $pdfD1 * $sigma / (2.0 * $sqrtT);
        $theta = $decay + $r * $price;                 // per year
        $rho = -$t * $price;                           // options on futures: r only discounts

        return compact('price', 'delta', 'gamma', 'vega', 'theta', 'rho');
    }
}
