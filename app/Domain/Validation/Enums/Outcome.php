<?php

namespace App\Domain\Validation\Enums;

/**
 * The scored result of a strategy trade or an influencer call (Validation context).
 * `flat` = inside the deadband; `pending` = not yet resolvable (no forward data).
 */
enum Outcome: string
{
    case Correct   = 'correct';
    case Incorrect = 'incorrect';
    case Flat      = 'flat';
    case Pending   = 'pending';

    /** A scored outcome counts toward win rate (correct or incorrect); flat/pending don't. */
    public function scored(): bool
    {
        return $this === self::Correct || $this === self::Incorrect;
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
