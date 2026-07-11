<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support;

use App\Domain\StrategyCompiler\Model\PassPhase;

/**
 * Fails on execute. Highest Input priority so it runs first — used to prove the
 * PassRunner halts on a critical error.
 */
final class FailingInputPass extends AbstractRecordingPass
{
    protected function succeeds(): bool
    {
        return false;
    }

    public function name(): string
    {
        return 'failing_input';
    }

    public function phase(): PassPhase
    {
        return PassPhase::Input;
    }

    public function priority(): int
    {
        return 100;
    }
}
