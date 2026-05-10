<?php

namespace App\Domain\Trades\Enums;

enum TradeSide: string
{
    case Buy = 'buy';
    case Sell = 'sell';
}
