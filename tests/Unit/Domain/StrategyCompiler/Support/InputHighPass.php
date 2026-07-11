<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support;

use App\Domain\StrategyCompiler\Model\PassPhase;

final class InputHighPass extends AbstractRecordingPass
{
    public function name(): string
    {
        return 'input_high';
    }

    public function phase(): PassPhase
    {
        return PassPhase::Input;
    }

    public function priority(): int
    {
        return 90;
    }
}
