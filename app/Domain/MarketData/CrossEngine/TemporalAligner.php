<?php

namespace App\Domain\MarketData\CrossEngine;

use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;
use Carbon\CarbonInterface;

/**
 * The one genuinely new rule for combining engines (docs/option-structure-engine/04 §4): aligning the
 * option-capture clock to the price-bar clock without cross-engine look-ahead. Given a price bar's
 * time, it returns the latest option capture index whose facts were already CONFIRMED by that time —
 * so a strategy evaluated at bar T can only see option structure knowable at T. This is what preserves
 * Backtest ≡ Forward across engines.
 *
 * Reads facts only. Generic by design: the same resolver aligns any two engine clocks (engines 3–10).
 */
final class TemporalAligner
{
    public function alignedCaptureIndex(string $underlying, ?string $series, string $cadence, CarbonInterface $barTime): ?int
    {
        $max = OptionStructureFact::query()
            ->where('underlying', strtoupper($underlying))
            ->when($series !== null, fn ($q) => $q->where('series', $series), fn ($q) => $q->whereNull('series'))
            ->where('cadence', $cadence)
            ->where('confirmed_at_ts', '<=', $barTime)
            ->max('confirmed_at_index');

        return $max === null ? null : (int) $max;
    }
}
