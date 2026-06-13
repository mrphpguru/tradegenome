<?php

namespace App\Domain\Validation\Enums;

/**
 * Whether an evaluated strategy signal opens or closes a position (Validation context).
 */
enum SignalKind: string
{
    case Entry = 'entry';
    case Exit  = 'exit';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
