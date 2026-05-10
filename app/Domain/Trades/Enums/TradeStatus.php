<?php

namespace App\Domain\Trades\Enums;

enum TradeStatus: string
{
    case Open = 'open';
    case Closed = 'closed';
    case Cancelled = 'cancelled';
}
