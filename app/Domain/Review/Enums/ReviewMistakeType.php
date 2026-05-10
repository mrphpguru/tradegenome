<?php

namespace App\Domain\Review\Enums;

enum ReviewMistakeType: string
{
    case None = 'none';
    case Entry = 'entry';
    case Exit = 'exit';
    case Sizing = 'sizing';
    case Stop = 'stop';
    case Target = 'target';
    case Patience = 'patience';
    case RuleBreak = 'rule_break';
    case EmotionalDecision = 'emotional_decision';
    case Other = 'other';
}
