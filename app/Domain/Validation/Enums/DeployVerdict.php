<?php

namespace App\Domain\Validation\Enums;

/**
 * The overall capital decision of a Thesis-vs-Reality review (Phase 3A). A single hard
 * kill-switch breach forces DoNotDeploy regardless of how green the rest looks; too little
 * evidence (or no thesis) is Inconclusive, never a fabricated go-ahead.
 */
enum DeployVerdict: string
{
    case Deploy = 'deploy';
    case DoNotDeploy = 'do_not_deploy';
    case Inconclusive = 'inconclusive';

    public function label(): string
    {
        return match ($this) {
            self::Deploy => 'Deploy',
            self::DoNotDeploy => 'Do not deploy',
            self::Inconclusive => 'Inconclusive',
        };
    }
}
