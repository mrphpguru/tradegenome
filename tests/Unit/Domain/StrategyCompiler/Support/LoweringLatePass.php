<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support;

use App\Domain\StrategyCompiler\Model\PassPhase;

/**
 * Highest priority of the fixtures, but in the Lowering phase — proves phase
 * ordering dominates priority (it must run last, not first).
 */
final class LoweringLatePass extends AbstractRecordingPass
{
    public function name(): string
    {
        return 'lowering_late';
    }

    public function phase(): PassPhase
    {
        return PassPhase::Lowering;
    }

    public function priority(): int
    {
        return 99;
    }
}
