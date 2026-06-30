<?php

namespace App\Domain\MarketData\Greeks;

/**
 * Recover implied volatility from a market option price by inverting Black-76. Bisection on
 * sigma — slower than Newton but unconditionally convergent and never overshoots into a
 * negative vol, which matters for an illiquid commodity board with noisy quotes. Returns null
 * when the price is outside the no-arbitrage band (below discounted intrinsic or above the
 * search ceiling), so the caller degrades greeks to null rather than fabricating an IV.
 */
final class ImpliedVolatilitySolver
{
    private const LOW = 1e-4;     // 0.01% vol floor
    private const HIGH = 5.0;     // 500% vol ceiling — covers expiry-day commodity spikes
    private const TOL = 1e-6;     // price-match tolerance
    private const MAX_ITER = 100;

    /**
     * @param  'CE'|'PE'  $type
     * @return float|null  implied vol as a decimal (0.18 = 18%), or null if not solvable
     */
    public function solve(string $type, float $marketPrice, float $f, float $k, float $t, float $r): ?float
    {
        if ($marketPrice <= 0.0 || $t <= 0.0 || $f <= 0.0 || $k <= 0.0) {
            return null;
        }

        $priceAt = fn (float $sigma): float => Black76::metrics($type, $f, $k, $t, $r, $sigma)['price'];

        $lo = self::LOW;
        $hi = self::HIGH;
        $fLo = $priceAt($lo) - $marketPrice;
        $fHi = $priceAt($hi) - $marketPrice;

        // No sign change across the bracket → price is unreachable by any vol in range.
        if ($fLo * $fHi > 0.0) {
            return null;
        }

        for ($i = 0; $i < self::MAX_ITER; $i++) {
            $mid = 0.5 * ($lo + $hi);
            $fMid = $priceAt($mid) - $marketPrice;

            if (abs($fMid) < self::TOL || ($hi - $lo) < self::TOL) {
                return $mid;
            }

            if ($fLo * $fMid < 0.0) {
                $hi = $mid;
            } else {
                $lo = $mid;
                $fLo = $fMid;
            }
        }

        return 0.5 * ($lo + $hi);
    }
}
