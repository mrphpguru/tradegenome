<?php

namespace App\Domain\Seeds\Personas;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Contracts\CanonicalPersona;
use App\Domain\Seeds\Scenarios\StrategyEvolutionScenario;

final class EvePersona implements CanonicalPersona
{
    public const ID = 'eve';

    public function __construct(private readonly StrategyEvolutionScenario $strategyEvolution)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function name(): string
    {
        return 'Eve — Strategy Evolver';
    }

    public function email(): string
    {
        return 'eve@tradegenome.test';
    }

    public function description(): string
    {
        return 'Iterates her strategy across three versions with measurable expectancy improvement. Substrate for StrategyEvolutionScenario.';
    }

    public function scenariosFor(DeterministicClock $clock): array
    {
        return [$this->strategyEvolution];
    }
}
