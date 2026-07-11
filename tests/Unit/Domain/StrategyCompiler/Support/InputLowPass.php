<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support;

use App\Domain\StrategyCompiler\Model\PassPhase;

final class InputLowPass extends AbstractRecordingPass
{
    public function name(): string
    {
        return 'input_low';
    }

    public function phase(): PassPhase
    {
        return PassPhase::Input;
    }

    public function priority(): int
    {
        return 10;
    }
}
