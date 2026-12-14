<?php

namespace App\Domain\Strategy\Enums;

/** Where a rule version stands on one market after approval (doc 101 stages; mockup 115). Live stages come in phase 3. */
enum StrategyStage: string
{
    case Paper = 'paper';
    case Paused = 'paused';

    public function label(): string
    {
        return match ($this) {
            self::Paper => 'On paper',
            self::Paused => 'Paper paused',
        };
    }
}
