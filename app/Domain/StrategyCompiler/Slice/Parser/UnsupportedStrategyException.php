<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Parser;

use RuntimeException;

/**
 * Raised when the MVP-001 mock parser is given anything other than the single
 * supported sentence. The message is deterministic (derived from the input).
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class UnsupportedStrategyException extends RuntimeException
{
    public static function forInput(string $input): self
    {
        return new self(sprintf(
            'MVP-001 supports only "Buy when Close > EMA(5)". Unsupported input: "%s".',
            $input,
        ));
    }
}
