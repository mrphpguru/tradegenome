<?php

namespace App\Domain\Validation\ValueObjects;

use App\Domain\Validation\Enums\ExitKind;

/**
 * One exit rule in a strategy ruleset (Validation context). `value` is the target/stop
 * distance or the time limit in bars; null for a signal exit.
 */
final readonly class ExitRule
{
    public function __construct(
        public ExitKind $kind,
        public ?float $value = null,
    ) {}
}
