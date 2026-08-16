<?php

namespace App\Domain\MarketData\Enums;

/**
 * ONE granularity vocabulary for the whole project: `m1`, `m15`, `h1`, `d1`.
 *
 * This enum used to spell the same timeframes backwards ('1m' where everything else stored 'm1'),
 * so the codebase carried two conventions and three translation tables between them. Each one was
 * a place a value could cross a boundary unconverted — and each one eventually did: a policy's
 * '1m' was written straight into instrument_bars.granularity (splitting every series in two), and
 * a watermark lookup queried '1m' against rows stored as 'm1' (matching nothing, so every sync
 * cold-started and re-fetched five days a minute).
 *
 * The values now match {@see \App\Domain\Dataset\Enums\Granularity} exactly, so conversion between
 * the two contexts is `Granularity::from($timeframe->value)` and cannot silently produce the wrong
 * token. Do not reintroduce a second spelling.
 */
enum Timeframe: string
{
    case M1  = 'm1';
    case M3  = 'm3';
    case M5  = 'm5';
    case M15 = 'm15';
    case M30 = 'm30';
    case H1  = 'h1';
    case H4  = 'h4';
    case D1  = 'd1';

    /**
     * Pick a sensible candle resolution for a trade window: fine resolution for
     * intraday trades, coarser as the window grows. MFE/MAE from candle high/low
     * is a resolution-bounded approximation — finer candles, tighter excursion.
     */
    public static function forWindow(int $minutes): self
    {
        return match (true) {
            $minutes <= 90        => self::M1,
            $minutes <= 360       => self::M5,
            $minutes <= 1440      => self::M15,
            $minutes <= 1440 * 7  => self::H1,
            default               => self::D1,
        };
    }
}
