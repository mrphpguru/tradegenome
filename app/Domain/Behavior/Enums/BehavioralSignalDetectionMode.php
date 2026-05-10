<?php

namespace App\Domain\Behavior\Enums;

enum BehavioralSignalDetectionMode: string
{
    case Automatic = 'automatic';
    case TraderConfirmed = 'trader_confirmed';
    case Manual = 'manual';
}
