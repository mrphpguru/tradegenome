<?php

namespace App\Domain\MarketData\Acquisition\Contracts;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Identity\Models\Instrument;

/**
 * Provider port for candle acquisition. One implementation per SOURCE — a broker, a data vendor,
 * an exchange feed, a file drop. The engine depends only on this interface and never names a
 * source, so adding one is "implement + register".
 *
 * A "provider" is NOT necessarily a broker, and nothing in this port may assume otherwise. There
 * is deliberately no token, no exchange segment, no expiry and no timezone in these signatures:
 * an implementation is handed a canonical {@see Instrument} and a UTC window, and is solely
 * responsible for translating that into whatever its source needs — a numeric token, an
 * `EXCHANGE:SYMBOL` string, a currency pair, a vendor series id — by reading its own row in
 * `provider_instrument_map`. That translation must never leak upward.
 *
 * FETCH ONLY. Implementations return normalized bars and persist NOTHING. Persistence belongs to
 * the canonical writer, which owns the one-bar-per-instant invariant; an adapter that wrote its own
 * facts would be free to invent a second definition of a duplicate, and a provider-specific fact
 * table is exactly what the architecture forbids.
 *
 * @see \App\Domain\MarketData\Acquisition\Services\BarWriter for where the returned bars land
 */
interface CandleAcquisition
{
    /** The source key this adapter serves — matches `provider_instrument_map.provider`. */
    public function provider(): string;

    /**
     * Whether this source can serve this canonical instrument at this granularity RIGHT NOW.
     *
     * Answered from the adapter's own mapping row and its source's real coverage — never from an
     * assumption about asset class, venue or country. A source with no identifier for the
     * instrument answers false; that is absence, not failure.
     */
    public function supports(Instrument $instrument, Granularity $granularity): bool;

    /**
     * Normalized bars for the window, timestamps in UTC, ascending.
     *
     * The window is UTC because canonical facts are UTC. A source that speaks exchange-local time
     * converts on the way out and on the way back — inside the adapter, where the venue's timezone
     * is a property of the source, not of TradeGenome.
     *
     * @return list<Bar>
     */
    public function fetch(Instrument $instrument, Granularity $granularity, TimeWindow $window): array;
}
