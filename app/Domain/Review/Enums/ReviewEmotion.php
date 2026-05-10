<?php

namespace App\Domain\Review\Enums;

enum ReviewEmotion: string
{
    case Calm = 'calm';
    case Confident = 'confident';
    case Uncertain = 'uncertain';
    case Anxious = 'anxious';
    case Fearful = 'fearful';
    case Greedy = 'greedy';
    case Fomo = 'fomo';
    case Frustrated = 'frustrated';
    case Impatient = 'impatient';
    case Neutral = 'neutral';
}
