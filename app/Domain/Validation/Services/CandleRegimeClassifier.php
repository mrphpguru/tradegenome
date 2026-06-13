<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\Contracts\RegimeClassifier;
use App\Domain\Validation\Enums\Regime;

/**
 * Validation-owned regime classifier (Validation context). Characterises a candle window
 * from its open→close net move and intraday range — deliberately NOT importing the MD-3
 * RegimeClassifier and not sharing a kernel (owner decision 2026-06-13). Operates purely on
 * Dataset `Bar`s handed in by the scoring service (which read them via DatasetGateway).
 *
 * Percentage thresholds (mirroring MD-3's, intentionally duplicated):
 *  |net| ≥ 0.5% → directional · range ≥ 1.5% → volatile · range ≤ 0.4% → low-vol · else range-bound.
 */
final class CandleRegimeClassifier implements RegimeClassifier
{
    private const TREND = 0.5;

    private const VOLATILE = 1.5;

    private const LOW_VOL = 0.4;

    /** @param Bar[] $bars */
    public function classify(array $bars): Regime
    {
        if (count($bars) < 2) {
            return Regime::Unknown;
        }

        $open = $bars[0]->open;
        if ($open <= 0.0) {
            return Regime::Unknown;
        }

        $close = $bars[array_key_last($bars)]->close;
        $high = max(array_map(fn (Bar $b) => $b->high, $bars));
        $low = min(array_map(fn (Bar $b) => $b->low, $bars));

        $net = ($close - $open) / $open * 100;
        $range = ($high - $low) / $open * 100;

        if (abs($net) >= self::TREND) {
            return $net > 0 ? Regime::TrendingUp : Regime::TrendingDown;
        }
        if ($range >= self::VOLATILE) {
            return Regime::Volatile;
        }
        if ($range <= self::LOW_VOL) {
            return Regime::LowVolatility;
        }

        return Regime::RangeBound;
    }
}
