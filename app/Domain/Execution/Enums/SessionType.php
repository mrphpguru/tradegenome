<?php

namespace App\Domain\Execution\Enums;

enum SessionType: string
{
    case PreMarket   = 'pre_market';
    case Opening     = 'opening';
    case MidDay      = 'mid_day';
    case Closing     = 'closing';
    case AfterHours  = 'after_hours';
    case Overnight   = 'overnight';
    case Weekend     = 'weekend';

    public function label(): string
    {
        return match ($this) {
            self::PreMarket  => 'Pre-Market',
            self::Opening    => 'Opening',
            self::MidDay     => 'Mid-Day',
            self::Closing    => 'Closing',
            self::AfterHours => 'After-Hours',
            self::Overnight  => 'Overnight',
            self::Weekend    => 'Weekend',
        };
    }
}
