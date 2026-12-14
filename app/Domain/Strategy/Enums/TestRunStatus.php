<?php

namespace App\Domain\Strategy\Enums;

enum TestRunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Waiting',
            self::Running => 'Testing',
            self::Done => 'Done',
            self::Failed => 'Failed',
        };
    }
}
