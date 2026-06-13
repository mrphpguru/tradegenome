<?php

namespace App\Domain\Validation\Enums;

/**
 * Lifecycle state of a validation run (Validation context).
 */
enum RunStatus: string
{
    case Queued   = 'queued';
    case Running  = 'running';
    case Complete = 'complete';
    case Failed   = 'failed';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
