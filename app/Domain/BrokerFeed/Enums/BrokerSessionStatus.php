<?php

namespace App\Domain\BrokerFeed\Enums;

enum BrokerSessionStatus: string
{
    case Active = 'active';
    case Expired = 'expired';
    case Error = 'error';
}
