<?php

namespace App\Domain\MarketData\Acquisition\Contracts;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\DTOs\SyncCounts;
use App\Domain\MarketData\Identity\Models\Instrument;

/**
 * Provider port for the Acquisition engine. One implementation per provider (SmartAPI, CSV,
 * Bhavcopy, vendor…). The engine depends ONLY on this interface — it never names a provider —
 * so a new source is "implement + register", with zero change to the orchestration engine.
 *
 * An implementation fetches the canonical instrument's bars for the window from its source and
 * persists them into the canonical store (idempotent upsert), returning the row accounting.
 */
interface CandleAcquisition
{
    /** The provider key this adapter serves (matches watch_set.provider). */
    public function provider(): string;

    /** Whether this adapter can serve the instrument/timeframe (e.g. has a token mapping). */
    public function supports(Instrument $instrument, Granularity $granularity): bool;

    /** Fetch + persist the window into the canonical store; return what happened. */
    public function acquire(Instrument $instrument, Granularity $granularity, TimeWindow $window): SyncCounts;
}
