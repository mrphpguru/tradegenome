<?php

namespace App\Domain\Journal\Enums;

enum EmotionState: string
{
    case Calm        = 'calm';
    case Confident   = 'confident';
    case Uncertain   = 'uncertain';
    case Anxious     = 'anxious';
    case Fearful     = 'fearful';
    case Greedy      = 'greedy';
    case Fomo        = 'fomo';
    case Frustrated  = 'frustrated';
    case Neutral     = 'neutral';

    public function label(): string
    {
        return match ($this) {
            self::Calm        => 'Calm',
            self::Confident   => 'Confident',
            self::Uncertain   => 'Uncertain',
            self::Anxious     => 'Anxious',
            self::Fearful     => 'Fearful',
            self::Greedy      => 'Greedy',
            self::Fomo        => 'FOMO',
            self::Frustrated  => 'Frustrated',
            self::Neutral     => 'Neutral',
        };
    }
}
