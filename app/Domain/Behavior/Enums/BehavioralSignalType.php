<?php

namespace App\Domain\Behavior\Enums;

enum BehavioralSignalType: string
{
    case PartialProfitTaken = 'partial_profit_taken';
    case OversizedPosition = 'oversized_position';
    case AveragedLoser = 'averaged_loser';
    case ScaledWinner = 'scaled_winner';

    case EarlyExit = 'early_exit';
    case OvertradingSession = 'overtrading_session';
    case FollowedPlan = 'followed_plan';

    case EmotionalExit = 'emotional_exit';
    case RevengeReentry = 'revenge_reentry';
    case Fear = 'fear';
    case Hesitation = 'hesitation';
}
