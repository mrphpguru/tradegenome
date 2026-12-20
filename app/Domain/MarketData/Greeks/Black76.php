<?php

namespace App\Domain\MarketData\Greeks;

/**
 * THE option maths for Laravel (owner 20 Dec 2026: "greek calculator must be universal"; SC-1 R19 library first):
 * Black-76 on the future / forward, discounted at the library's rate, implied volatility by bisection, delta and the
 * other Greeks. Settings come from config/option_rules.json › pricing, the same ones Sentinel's options/pricing.py and
 * the pages' resources/js/option-payoff.js use; a cross-language test (test_sentinel_options_library.py) keeps the three
 * equal. Every chain page, structure read model and builder check reads this class: never another copy.
 *
 * Raw units in metrics() (vega per 1.00 of vol, theta per year, rho per 1.00 of rate); greeks() gives the display units
 * every engine uses (theta per calendar day, vega per 1 volatility point). Greeks are estimates from stored prices.
 */
final class Black76
{
    private static ?array $settings = null;

    /** @return array{rate: float, iv_low: float, iv_high: float, iv_steps: int} */
    public static function settings(): array
    {
        if (self::$settings === null) {
            $p = json_decode((string) file_get_contents(base_path('config/option_rules.json')), true, 512, JSON_THROW_ON_ERROR)['pricing'];
            self::$settings = ['rate' => (float) $p['rate'], 'iv_low' => (float) $p['iv_low'], 'iv_high' => (float) $p['iv_high'],
                'iv_steps' => (int) $p['iv_steps']];
        }

        return self::$settings;
    }

    public static function rate(): float
    {
        return self::settings()['rate'];
    }

    public static function pdf(float $x): float
    {
        return exp(-0.5 * $x * $x) / sqrt(2.0 * M_PI);
    }

    /** Standard-normal CDF from erf to ~1e-15 (the same series / continued fraction as option-payoff.js). */
    public static function cdf(float $x): float
    {
        return 0.5 * (1.0 + self::erf($x / M_SQRT2));
    }

    public static function erf(float $x): float
    {
        $s = $x < 0 ? -1.0 : 1.0;
        $a = abs($x);
        if ($a < 2.5) {
            $sum = $a;
            $term = $a;
            for ($n = 1; $n < 200 && abs($term) > 1e-17 * abs($sum); $n++) {
                $term *= -$a * $a / $n;
                $sum += $term / (2 * $n + 1);
            }

            return $s * (2 / sqrt(M_PI)) * $sum;
        }
        $f = $a;
        $c = $a;
        $d = 0.0;
        for ($i = 1; $i < 200; $i++) {
            $k = $i / 2;
            $d = $a + $k * $d;
            $d = 1 / ($d == 0.0 ? 1e-300 : $d);
            $c = $a + $k / $c;
            if ($c == 0.0) {
                $c = 1e-300;
            }
            $delta = $c * $d;
            $f *= $delta;
            if (abs($delta - 1) < 1e-16) {
                break;
            }
        }

        return $s * (1 - exp(-$a * $a) / ($f * sqrt(M_PI)));
    }

    /** The option's price (discounted at the library rate unless $r is given); intrinsic once expired or with no vol. */
    public static function price(float $f, float $k, float $t, float $vol, bool $isCall, ?float $r = null): float
    {
        $r ??= self::rate();
        if ($vol <= 0 || $t <= 0) {
            return max(0.0, $isCall ? $f - $k : $k - $f) * exp(-$r * max($t, 0.0));
        }

        return self::metrics($isCall ? 'CE' : 'PE', $f, $k, $t, $r, $vol)['price'];
    }

    /**
     * Implied volatility (decimal) from an observed price, or null when no volatility in the library's range gives it
     * (at / below intrinsic, above the no-arbitrage ceiling, expired, missing inputs).
     */
    public static function impliedVol(float $price, float $f, float $k, float $t, bool $isCall, ?float $r = null): ?float
    {
        if ($price <= 0 || $f <= 0 || $k <= 0 || $t <= 0) {
            return null;
        }
        $s = self::settings();
        [$lo, $hi] = [$s['iv_low'], $s['iv_high']];
        if ($price <= self::price($f, $k, $t, $lo, $isCall, $r) || $price >= self::price($f, $k, $t, $hi, $isCall, $r)) {
            return null;
        }
        for ($i = 0; $i < $s['iv_steps']; $i++) {
            $m = ($lo + $hi) / 2;
            if (self::price($f, $k, $t, $m, $isCall, $r) < $price) {
                $lo = $m;
            } else {
                $hi = $m;
            }
        }

        return ($lo + $hi) / 2;
    }

    /** Delta (discounted, as every engine uses); the intrinsic sign once expired; null with no volatility. */
    public static function delta(float $f, float $k, float $t, ?float $vol, bool $isCall, ?float $r = null): ?float
    {
        if ($t <= 0) {
            $itm = $isCall ? $f > $k : $f < $k;

            return $itm ? ($isCall ? 1.0 : -1.0) : 0.0;
        }
        if ($vol === null || $vol <= 0) {
            return null;
        }

        return self::metrics($isCall ? 'CE' : 'PE', $f, $k, $t, $r ?? self::rate(), $vol)['delta'];
    }

    /**
     * Display Greeks, the same as Sentinel's pricing.greeks(): delta, gamma, theta per calendar day, vega per 1 vol point.
     *
     * @return array{delta: float, gamma: float, theta: float, vega: float}
     */
    public static function greeks(float $f, float $k, float $t, float $vol, bool $isCall, ?float $r = null): array
    {
        if ($vol <= 0 || $t <= 0) {
            $itm = $isCall ? $f > $k : $f < $k;

            return ['delta' => $itm ? ($isCall ? 1.0 : -1.0) : 0.0, 'gamma' => 0.0, 'theta' => 0.0, 'vega' => 0.0];
        }
        $m = self::metrics($isCall ? 'CE' : 'PE', $f, $k, $t, $r ?? self::rate(), $vol);

        return ['delta' => $m['delta'], 'gamma' => $m['gamma'], 'theta' => $m['theta'] / 365, 'vega' => $m['vega'] / 100];
    }

    /**
     * Price + raw greeks for one option leg.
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
        $pdfD1 = self::pdf($d1);
        $isCall = $type === 'CE';

        $price = $isCall
            ? $disc * ($f * self::cdf($d1) - $k * self::cdf($d2))
            : $disc * ($k * self::cdf(-$d2) - $f * self::cdf(-$d1));
        $delta = $isCall ? $disc * self::cdf($d1) : $disc * (self::cdf($d1) - 1);
        $gamma = $disc * $pdfD1 / ($f * $vol);
        $vega = $f * $disc * $pdfD1 * $sqrtT;
        $theta = -$f * $disc * $pdfD1 * $sigma / (2.0 * $sqrtT) + $r * $price;
        $rho = -$t * $price;

        return compact('price', 'delta', 'gamma', 'vega', 'theta', 'rho');
    }
}
