<?php

namespace App\Domain\Journal\Enums;

enum SetupType: string
{
    case Breakout            = 'breakout';
    case Pullback            = 'pullback';
    case Reversal            = 'reversal';
    case TrendContinuation   = 'trend_continuation';
    case Range               = 'range';
    case Fakeout             = 'fakeout';
    case NewsEvent           = 'news_event';
    case Other               = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Breakout            => 'Breakout',
            self::Pullback            => 'Pullback',
            self::Reversal            => 'Reversal',
            self::TrendContinuation   => 'Trend Continuation',
            self::Range               => 'Range',
            self::Fakeout             => 'Fakeout',
            self::NewsEvent           => 'News Event',
            self::Other               => 'Other',
        };
    }
}
