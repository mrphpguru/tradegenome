<?php

namespace App\Domain\MarketData\Time\Exceptions;

use RuntimeException;

/** Thrown when an operation is meaningless for the context's mode — e.g. stepping a LIVE cursor. */
final class InvalidContextTransition extends RuntimeException
{
    public static function cannotMoveLiveCursor(int $contextId): self
    {
        return new self(
            "Market context {$contextId} is LIVE: its cursor is the moving present and cannot be "
            .'stepped. Create a REPLAY context to examine a historical instant.'
        );
    }
}
