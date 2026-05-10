<?php

namespace App\Domain\Execution\Enums;

enum ExecutionEnvironment: string
{
    case Live     = 'live';
    case Paper    = 'paper';
    case Backtest = 'backtest';
    case Replay   = 'replay';

    public function label(): string
    {
        return match ($this) {
            self::Live     => 'Live',
            self::Paper    => 'Paper',
            self::Backtest => 'Backtest',
            self::Replay   => 'Replay',
        };
    }
}
