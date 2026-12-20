<?php

namespace App\Domain\MarketData\Greeks;

use App\Domain\MarketData\Sessions\SessionCatalog;
use App\Domain\MarketData\DTOs\OptionGreeks;
use App\Domain\MarketData\DTOs\StrikeGreeks;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Derives IV + greeks for a captured option chain on read (MSC / strategy-lab greek layer).
 * Uses the capture's front-future LTP as the Black-76 underlying and its instant as "now", so
 * historical captures re-derive identically — the basis for greek-based strategy backtests.
 * The maths and the rate are THE option library's (Black76, config/option_rules.json › pricing); per-exchange expiry
 * close times come from config('marketdata.greeks').
 */
final class OptionGreeksCalculator
{

    /**
     * One leg → its greeks, or null if the inputs can't yield a real IV.
     *
     * @param  'CE'|'PE'  $type
     */
    public function forLeg(
        string $type,
        float $marketPrice,
        float $future,
        float $strike,
        CarbonImmutable $capturedAt,
        CarbonImmutable $expiry,
    ): ?OptionGreeks {
        $r = Black76::rate();  // THE library rate (config/option_rules.json › pricing), as Sentinel
        $t = $this->yearsTo($capturedAt, $expiry);

        $iv = Black76::impliedVol($marketPrice, $future, $strike, $t, $type === 'CE', $r);
        if ($iv === null) {
            return null;
        }

        $m = Black76::metrics($type, $future, $strike, $t, $r, $iv);

        return new OptionGreeks(
            iv: $iv,
            delta: $m['delta'],
            gamma: $m['gamma'],
            vega: $m['vega'] / 100.0,    // per 1% vol
            theta: $m['theta'] / 365.0,  // per calendar day
            rho: $m['rho'] / 100.0,      // per 1% rate
            theoPrice: $m['price'],
        );
    }

    /**
     * Enrich every strike of a capture with CE/PE greeks. Skips a side with no LTP or no
     * usable future reference (greeks need an underlying), returning null for that side.
     *
     * @return Collection<int, StrikeGreeks>
     */
    public function forCapture(OptionChainCapture $capture): Collection
    {
        $future = (float) ($capture->future_ref ?? 0.0);
        $capturedAt = CarbonImmutable::parse($capture->captured_at);
        $expiry = $this->expiryInstant($capture);

        return $capture->strikes
            ->map(function ($s) use ($future, $capturedAt, $expiry) {
                $strike = (float) $s->strike;

                $ce = ($future > 0 && $s->ce_ltp !== null && (float) $s->ce_ltp > 0)
                    ? $this->forLeg('CE', (float) $s->ce_ltp, $future, $strike, $capturedAt, $expiry)
                    : null;

                $pe = ($future > 0 && $s->pe_ltp !== null && (float) $s->pe_ltp > 0)
                    ? $this->forLeg('PE', (float) $s->pe_ltp, $future, $strike, $capturedAt, $expiry)
                    : null;

                return new StrikeGreeks($strike, $ce, $pe);
            })
            ->values();
    }

    /** Calendar year-fraction, floored so an at-expiry capture can't divide by zero. */
    private function yearsTo(CarbonImmutable $from, CarbonImmutable $expiry): float
    {
        $floor = (float) config('marketdata.greeks.min_year_fraction', 1e-5);
        $years = $from->diffInSeconds($expiry, false) / (365.0 * 24 * 60 * 60);

        return max($floor, $years);
    }

    /** Expiry date resolved to its exchange's session-close instant (IST). */
    private function expiryInstant(OptionChainCapture $capture): CarbonImmutable
    {
        $closes = (array) config('marketdata.greeks.expiry_close', []);
        $close = $closes[$capture->exchange] ?? SessionCatalog::marketHours((string) $capture->exchange)['close'];  // doc 75
        [$h, $m] = array_map('intval', explode(':', $close));

        // Build the instant from the date STRING in IST — expiry_date is cast in the app
        // timezone (often UTC), so setTime() on it directly would shift the close by the offset.
        $dateStr = CarbonImmutable::parse($capture->expiry_date)->format('Y-m-d');

        return CarbonImmutable::parse($dateStr, 'Asia/Kolkata')->setTime($h, $m);
    }
}
