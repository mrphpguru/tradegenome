<?php

namespace App\Domain\Validation\Enums;

/**
 * The verdict on one declared-vs-actual line of the Thesis-vs-Reality review (Phase 3A).
 * Descriptive grades, not a score — each row says how the signed hypothesis held up.
 */
enum VerdictOutcome: string
{
    case Supported = 'supported';        // declared expectation met / read correct
    case NotSupported = 'not_supported'; // missed, or a kill-switch breached
    case Caution = 'caution';            // behavioural drift / read with care (e.g. over-trading)
    case Insufficient = 'insufficient';  // not enough evidence to judge this line
    case NotDeclared = 'not_declared';   // the trader did not pre-register this expectation

    public function label(): string
    {
        return match ($this) {
            self::Supported => 'Supported',
            self::NotSupported => 'Not supported',
            self::Caution => 'Caution',
            self::Insufficient => 'Insufficient data',
            self::NotDeclared => 'Not declared',
        };
    }
}
