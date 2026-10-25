<?php

namespace App\Domain\Execution\Enums;

enum ExecutionStatus: string
{
    case Planned   = 'planned';
    case Open      = 'open';
    case Closed    = 'closed';
    case Cancelled = 'cancelled';
    case Abandoned = 'abandoned';
    case Voided    = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Planned   => 'Planned',
            self::Open      => 'Open',
            self::Closed    => 'Closed',
            self::Cancelled => 'Cancelled',
            self::Abandoned => 'Abandoned',
            self::Voided    => 'Voided',
        };
    }
}
