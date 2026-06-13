<?php

namespace App\Domain\Validation\Enums;

/**
 * Lifecycle of a strategy definition (Validation context): a draft, a fully encoded
 * ruleset, or one that has been validated by a run. Status only — no evaluation logic.
 */
enum StrategyStatus: string
{
    case Draft     = 'draft';
    case Encoded   = 'encoded';
    case Validated = 'validated';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
