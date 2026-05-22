<?php

namespace App\Domain\Seeds\Personas;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Contracts\CanonicalPersona;
use App\Domain\Seeds\Scenarios\Legacy\LegacyCleanTraderScenario;

final class LegacyCleanTraderPersona implements CanonicalPersona
{
    public const ID = 'legacy_clean_trader';

    public function __construct(private readonly LegacyCleanTraderScenario $scenario)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function name(): string
    {
        return 'Legacy Clean Trader';
    }

    public function email(): string
    {
        return 'legacy-clean-trader@tradegenome.test';
    }

    public function description(): string
    {
        return 'Phase 5 substrate. Only legacy trades, all clean — migrates without anomaly halting.';
    }

    public function scenariosFor(DeterministicClock $clock): array
    {
        return [$this->scenario];
    }
}
