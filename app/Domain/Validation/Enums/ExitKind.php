<?php

namespace App\Domain\Validation\Enums;

/**
 * How a strategy position closes (Validation context): a profit target, a stop, a time
 * limit (in bars), or an opposing signal.
 */
enum ExitKind: string
{
    case Target = 'target';
    case Stop   = 'stop';
    case Time   = 'time';
    case Signal = 'signal';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
