<?php

namespace App\Domain\Validation\Enums;

/**
 * How long a trade is expected to stay open (Strategy Thesis, Step 0.6). Drives the right
 * risk/margin model (an intraday "scalp" dragged overnight carries gap/event risk it was never
 * sized for); expected vs actual holding is a second behavioral-drift alarm beside frequency.
 */
enum HoldingExpectation: string
{
    case Minutes = 'minutes';
    case Hours = 'hours';
    case OneDay = 'one_day';
    case SeveralDays = 'several_days';
    case Weeks = 'weeks';

    public function label(): string
    {
        return match ($this) {
            self::Minutes => 'Minutes',
            self::Hours => 'Hours',
            self::OneDay => '1 day',
            self::SeveralDays => 'Several days',
            self::Weeks => 'Weeks',
        };
    }
}
