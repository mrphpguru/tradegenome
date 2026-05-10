<?php

namespace App\Domain\Execution\Enums;

enum LegKind: string
{
    case Entry        = 'entry';
    case ScaleIn      = 'scale_in';
    case PartialExit  = 'partial_exit';
    case Exit         = 'exit';
    case Stop         = 'stop';
    case Target       = 'target';

    public function isOpening(): bool
    {
        return in_array($this, [self::Entry, self::ScaleIn], true);
    }

    public function isClosing(): bool
    {
        return in_array($this, [self::PartialExit, self::Exit, self::Stop, self::Target], true);
    }
}
