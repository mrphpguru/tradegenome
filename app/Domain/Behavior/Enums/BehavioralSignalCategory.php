<?php

namespace App\Domain\Behavior\Enums;

enum BehavioralSignalCategory: string
{
    case PositionManagement = 'position_management';
    case PlanAdherence = 'plan_adherence';
    case RiskManagement = 'risk_management';
    case SessionBehavior = 'session_behavior';
    case Psychology = 'psychology';
}
