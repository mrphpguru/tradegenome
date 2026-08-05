<?php

namespace App\Domain\Dataset\Services;

use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Acquisition\Services\LegacyCandleWriteGuard;

/**
 * Builds a continuous front-month series for a futures underlying (Dataset Explorer,
 * Phase 5). Front-month roll, materialised at build time (not in the reader): for each
 * timestamp it takes the bar from the **nearest-expiry contract that still has data**
 * there, so the series rolls naturally when the front contract's data ends. Real traded
 * prices — a price gap at each roll is inherent and accepted (owner decision 2026-06-13).
 *
 * The result is stored as a sentinel series (contract_expiry='front'); read it with
 * DatasetQuery contractExpiry='front'. Pure transformation over already-ingested
 * per-contract candles — no external calls, deterministic, idempotent.
 */
final class ContinuousFrontMonthBuilder
{
    public const SENTINEL = 'front';

    /** @return int continuous bars written */
    public function build(string $instrument, Granularity $granularity, DataSource $source): int
    {
        $contracts = MarketCandle::query()
            ->where('instrument', $instrument)
            ->where('granularity', $granularity->value)
            ->where('source', $source->value)
            ->whereNotIn('contract_expiry', ['', self::SENTINEL]) // real dated contracts only
            ->orderBy('ts')
            ->get();

        if ($contracts->isEmpty()) {
            return 0;
        }

        $written = 0;
        foreach ($contracts->groupBy(fn (MarketCandle $c) => $c->ts->toDateTimeString()) as $barsAtTs) {
            // contract_expiry is 'YYYY-MM-DD' → ascending sort = nearest expiry = front month.
            $front = $barsAtTs->sortBy('contract_expiry')->first();

            // Doubly retired: this materialises a `'front'` pseudo-instrument, which the canonical
            // architecture forbids outright. Front/continuous is a DERIVED READ MODEL over dated
            // contracts, never a stored identity.
            LegacyCandleWriteGuard::check('ContinuousFrontMonthBuilder');
            MarketCandle::updateOrCreate(
                [
                    'instrument' => $instrument,
                    'granularity' => $granularity->value,
                    'source' => $source->value,
                    'contract_expiry' => self::SENTINEL,
                    'ts' => $front->ts,
                ],
                [
                    'segment' => $front->segment,
                    'open' => $front->open,
                    'high' => $front->high,
                    'low' => $front->low,
                    'close' => $front->close,
                    'volume' => $front->volume,
                    'oi' => $front->oi,
                    'ts_utc' => $front->ts_utc,   // Phase 1 (F2) — carried through from the source contract row
                ],
            );
            $written++;
        }

        return $written;
    }
}
