<?php

namespace App\Domain\Analytics\Enums;

enum PeriodGranularity: string
{
    case Day     = 'day';
    case Week    = 'week';
    case Month   = 'month';
    case Quarter = 'quarter';
    case Version = 'version';
    case Custom  = 'custom';
}
