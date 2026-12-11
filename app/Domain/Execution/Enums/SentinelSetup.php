<?php

namespace App\Domain\Execution\Enums;

/**
 * The setup a real trade came from, as the trader tagged it on Telegram (66_TRADE_SETUP_TAG.md). The values are the
 * Sentinel rule ids the alerts use; `own` is the trader's own idea. Not a judgement of the trade, only its source.
 */
enum SentinelSetup: string
{
    case Ema5 = 'ema5';
    case EmaBuy = 'emabuy';
    case FvgChoch = 'ngfvg';
    case Trend200 = 'trend200';
    case AsiaBox = 'asiabo';
    case NewsBracket = 'newsbr';
    case AsiaFvg = 'asiafvg';
    case Own = 'own';

    public function label(): string
    {
        return match ($this) {
            self::Ema5 => 'EMA5',
            self::EmaBuy => 'EMA buy 15M',
            self::FvgChoch => 'FVG after CHoCH',
            self::Trend200 => 'EMA200 trendline F1',
            self::AsiaBox => 'Asia box breakout',
            self::NewsBracket => 'News bracket',
            self::AsiaFvg => 'Asia sweep FVG 5M',
            self::Own => 'Own idea',
        };
    }
}
