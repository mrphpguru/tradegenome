<?php

namespace App\Domain\Seeds\Personas;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Contracts\CanonicalPersona;
use App\Domain\Seeds\Scenarios\Legacy\LegacyAnomalousTraderScenario;

final class LegacyAnomalousTraderPersona implements CanonicalPersona
{
    public const ID = 'legacy_anomalous_trader';

    public function __construct(private readonly LegacyAnomalousTraderScenario $scenario)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function name(): string
    {
        return 'Legacy Anomalous Trader';
    }

    public function email(): string
    {
        return 'legacy-anomalous-trader@tradegenome.test';
    }

    public function description(): string
    {
        return 'Phase 5 substrate. Legacy trades with deliberate anomalies — proves anomaly halting works.';
    }

    public function scenariosFor(DeterministicClock $clock): array
    {
        return [$this->scenario];
    }
}
