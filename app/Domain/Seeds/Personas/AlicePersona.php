<?php

namespace App\Domain\Seeds\Personas;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Contracts\CanonicalPersona;
use App\Domain\Seeds\Scenarios\DisciplinedScalerScenario;

final class AlicePersona implements CanonicalPersona
{
    public const ID = 'alice';

    public function __construct(private readonly DisciplinedScalerScenario $disciplinedScaler)
    {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function name(): string
    {
        return 'Alice — Patient Scaler';
    }

    public function email(): string
    {
        return 'alice@tradegenome.test';
    }

    public function description(): string
    {
        return 'Disciplined scaler. Adds size only when the position is working. Substrate for DisciplinedScalerScenario.';
    }

    public function scenariosFor(DeterministicClock $clock): array
    {
        return [$this->disciplinedScaler];
    }
}
