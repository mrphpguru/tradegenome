<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support;

use App\Domain\StrategyCompiler\Model\PassPhase;

/**
 * Same phase + priority as {@see InputTieBravoPass}; name breaks the tie
 * ("input_alpha" sorts before "input_bravo").
 */
final class InputTieAlphaPass extends AbstractRecordingPass
{
    public function name(): string
    {
        return 'input_alpha';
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
