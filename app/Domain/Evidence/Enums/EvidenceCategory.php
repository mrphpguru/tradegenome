<?php

namespace App\Domain\Evidence\Enums;

enum EvidenceCategory: string
{
    case Setup      = 'setup';
    case Entry      = 'entry';
    case Adjustment = 'adjustment';
    case Hedge      = 'hedge';
    case Exit       = 'exit';
    case Mistake    = 'mistake';
    case Review     = 'review';

    public function label(): string
    {
        return ucwords($this->value);
    }
}
