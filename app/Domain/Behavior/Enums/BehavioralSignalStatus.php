<?php

namespace App\Domain\Behavior\Enums;

enum BehavioralSignalStatus: string
{
    case Detected = 'detected';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
    case Superseded = 'superseded';
    case Provisional = 'provisional';
}
