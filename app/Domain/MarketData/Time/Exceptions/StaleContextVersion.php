<?php

namespace App\Domain\MarketData\Time\Exceptions;

use RuntimeException;

/**
 * Thrown when a writer tries to move a cursor from a version that is no longer current.
 *
 * Two windows can drive one context. Without this the second write wins by accident and the first
 * user's cursor jumps somewhere they never asked for; with it, the loser is told so and can reload.
 */
final class StaleContextVersion extends RuntimeException
{
    public function __construct(
        public readonly int $contextId,
        public readonly int $expectedVersion,
        public readonly int $actualVersion,
    ) {
        parent::__construct(
            "Market context {$contextId} has moved on: this writer holds version {$expectedVersion}, "
            ."the stored context is at version {$actualVersion}. Reload the context and retry — the "
            .'cursor was not changed.'
        );
    }
}
