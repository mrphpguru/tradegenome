<?php

namespace App\Domain\Review\Enums;

enum ReviewStrengthType: string
{
    case Patience = 'patience';
    case Discipline = 'discipline';
    case Sizing = 'sizing';
    case EntryQuality = 'entry_quality';
    case ExitQuality = 'exit_quality';
    case RiskControl = 'risk_control';
    case Adaptation = 'adaptation';
    case Other = 'other';
}
