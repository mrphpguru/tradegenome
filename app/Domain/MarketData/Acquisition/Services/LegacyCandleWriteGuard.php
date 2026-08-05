<?php

namespace App\Domain\MarketData\Acquisition\Services;

use RuntimeException;

/**
 * Blocks every write to the legacy `market_candles` store.
 *
 * `instrument_bars` is the permanent bar fact store. `market_candles` is development-era legacy:
 * it carries a corrupt second timestamp (`ts`, which drifted to a double-converted +660 offset on
 * a growing share of rows), a `'front'` pseudo-instrument identity the architecture forbids, and
 * series for markets no `collection_policy` enables.
 *
 * That defect is not being repaired — the path is being retired. This guard is the proof that it
 * cannot come back: any legacy writer still reachable in production fails loudly instead of
 * quietly appending another malformed row. A retired path that merely "should not run" is not
 * retired, it is dormant.
 *
 * The escape hatch exists only so the archive/restore and read-only forensic tooling can still
 * touch the table deliberately. It is OFF by default and must never be enabled by a scheduler.
 */
final class LegacyCandleWriteGuard
{
    public static function check(string $caller): void
    {
        if (config('marketdata.legacy_candle_writes_enabled', false) === true) {
            return;
        }

        throw new RuntimeException(
            "Legacy market_candles write blocked from {$caller}. instrument_bars is the canonical "
            .'bar store; write through BarWriter. This path is retired, not broken — see '
            .'docs/api-work/11_CLEAN_DATA_RESET_PLAN.md.'
        );
    }
}
