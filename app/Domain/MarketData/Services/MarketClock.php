<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\MarketDataProvider;
use App\Domain\MarketData\DTOs\Candle;
use App\Domain\MarketData\DTOs\MarketInstrument;
use Carbon\CarbonImmutable;

/**
 * LE-1C · decides the timestamp the cockpit evaluates against.
 *
 *  - Market live (the latest candle is fresh)         → now()
 *  - Market closed but data is recent (last session)  → the latest candle timestamp
 *  - Genuinely stale (no candle for days) / no data   → now()  (so the engines' own
 *    STALE_DATA / NO_PRICE_DATA guards still fire — this service never suppresses them)
 *
 * Freshness is the open/closed proxy (no hardcoded session calendar, so holidays and
 * early closes are handled for free): if the most recent candle is within the live
 * window the market is live; if it is older but within a few sessions the market is
 * simply closed and we anchor to that candle; if it is ancient the feed is broken and we
 * fall back to now() to let the engines surface staleness honestly.
 */
final class MarketClock
{
    /** Last candle within this many minutes of now ⇒ market is live ⇒ evaluate at now(). */
    private const LIVE_WINDOW_MINUTES = 15;

    /** Older than the live window but within this many days ⇒ closed ⇒ evaluate at the candle. */
    private const MAX_RECENT_DAYS = 4;

    public function __construct(
        private readonly MarketDataProvider $provider,
        private readonly InstrumentProfileRegistry $registry,
    ) {}

    public function evaluationTime(string $symbol, ?CarbonImmutable $now = null): CarbonImmutable
    {
        $now ??= CarbonImmutable::now();
        $last = $this->latestCandleTime($symbol, $now);

        if ($last === null) {
            return $now; // no data → engines return NO_PRICE_DATA
        }

        if (abs($now->diffInMinutes($last)) <= self::LIVE_WINDOW_MINUTES) {
            return $now; // market live — evaluate in real time
        }

        if (abs($now->diffInDays($last)) <= self::MAX_RECENT_DAYS) {
            return $last; // market closed, data recent — evaluate against the latest candle
        }

        return $now; // genuinely stale (broken feed) → preserve STALE_DATA
    }

    private function latestCandleTime(string $symbol, CarbonImmutable $now): ?CarbonImmutable
    {
        $profile = $this->registry->for($symbol);

        try {
            $candles = $this->provider->getCandles(
                new MarketInstrument($profile->symbol, $profile->market),
                $now->subDays(7),
                $now,
                $profile->workingTimeframe,
            );
        } catch (\Throwable) {
            return null;
        }

        $candles = array_values(array_filter($candles, static fn (Candle $c) => $c->timestamp->lte($now)));
        if ($candles === []) {
            return null;
        }
        usort($candles, static fn (Candle $a, Candle $b) => $a->timestamp <=> $b->timestamp);

        return $candles[count($candles) - 1]->timestamp;
    }
}
