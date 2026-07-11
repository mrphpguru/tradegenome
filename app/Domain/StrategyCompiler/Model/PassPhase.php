<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Model;

/**
 * PassPhase is the coarse pipeline stage a compiler pass belongs to.
 *
 * The order() value defines the deterministic phase ordering used by the
 * PassRunner (input runs before intent, intent before validation, and so on).
 * It mirrors the high-level pipeline in SC-1_05_COMPILER_PASSES.
 */
enum PassPhase: string
{
    case Input = 'input';
    case Intent = 'intent';
    case Validation = 'validation';
    case Lowering = 'lowering';

    /**
     * Deterministic sort key for the phase. Lower runs earlier.
     */
    public function order(): int
    {
        return match ($this) {
            self::Input => 0,
            self::Intent => 1,
            self::Validation => 2,
            self::Lowering => 3,
        };
    }
}
