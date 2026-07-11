<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support;

use App\Domain\StrategyCompiler\Model\PassPhase;

/**
 * Same phase + priority as {@see InputTieAlphaPass}; sorts after it by name.
 */
final class InputTieBravoPass extends AbstractRecordingPass
{
    public function name(): string
    {
        return 'input_bravo';
    }

    public function phase(): PassPhase
    {
        return PassPhase::Input;
    }

    public function priority(): int
    {
        return 50;
    }
}
