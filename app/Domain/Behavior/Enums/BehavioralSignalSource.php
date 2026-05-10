<?php

namespace App\Domain\Behavior\Enums;

enum BehavioralSignalSource: string
{
    case TradeLegs = 'trade_legs';
    case ExecutionMetrics = 'execution_metrics';
    case JournalEntry = 'journal_entry';
    case LifecycleEvent = 'lifecycle_event';
    case Manual = 'manual';
}
