<?php

namespace App\Domain\Behavior\Enums;

enum BehavioralSignalSeverity: string
{
    case Info = 'info';
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Critical = 'critical';
}
