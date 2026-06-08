<?php

namespace App\Domain\MarketData\Enums;

enum Timeframe: string
{
    case M1  = '1m';
    case M3  = '3m';
    case M5  = '5m';
    case M15 = '15m';
    case M30 = '30m';
    case H1  = '1h';
    case H4  = '4h';
    case D1  = '1d';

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
