<?php

namespace App\Domain\Strategy\Enums;

enum SearchStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case Stopped = 'stopped';

    public function isOpen(): bool
    {
        return $this === self::Queued || $this === self::Running;
    }
}
