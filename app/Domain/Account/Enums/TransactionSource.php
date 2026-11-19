<?php

namespace App\Domain\Account\Enums;

enum TransactionSource: string
{
    case Broker = 'broker';   // read from the broker; never edited
    case Manual = 'manual';   // typed in by the trader (later: cash kept outside a broker, corrections)
}
