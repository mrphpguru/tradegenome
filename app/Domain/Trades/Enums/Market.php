<?php

namespace App\Domain\Trades\Enums;

enum Market: string
{
    case MCX = 'mcx';
    case NSE = 'nse';
    case BSE = 'bse';
    case NYSE = 'nyse';
    case NASDAQ = 'nasdaq';
    case Forex = 'forex';
    case Crypto = 'crypto';
    case Other = 'other';
}
