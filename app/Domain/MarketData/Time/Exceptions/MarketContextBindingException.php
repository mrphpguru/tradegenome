<?php

namespace App\Domain\MarketData\Time\Exceptions;

use RuntimeException;

/**
 * Thrown when replay-aware code asks what time it is and no context has been declared.
 *
 * This exception exists so that the alternative — quietly answering with the wall clock — is
 * impossible. A forgotten binding must surface as a loud failure during development, never as a
 * replay that silently shows today's market while claiming to show a historical one.
 */
final class MarketContextBindingException extends RuntimeException
{
    public static function notBound(): self
    {
        return new self(
            'No market context is bound. Replay-aware code must declare which market instant it is '
            .'examining before reading market data. Bind one via MarketContextBinding::bind() '
            .'(ContextConductor::create/load produce it). This is never defaulted to the current '
            .'time, because a replay that falls back to "now" shows the future without saying so.'
        );
    }
}
