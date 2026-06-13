<?php

namespace App\Domain\Validation\Enums;

/**
 * Trading style of a strategy definition (Validation context).
 */
enum Style: string
{
    case Intraday   = 'intraday';
    case Swing      = 'swing';
    case Positional = 'positional';
    case Options    = 'options';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
