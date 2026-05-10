<?php

namespace App\Domain\Behavior\Enums;

enum BehavioralSignalTier: string
{
    case Mechanical = 'mechanical';
    case BehavioralInference = 'behavioral_inference';
    case Psychological = 'psychological';
}
