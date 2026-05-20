<?php

namespace App\Domain\Seeds\Personas;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Contracts\CanonicalPersona;
use App\Domain\Seeds\Scenarios\AveragingLoserScenario;
use App\Domain\Seeds\Scenarios\OversizedPositionScenario;

final class CarolPersona implements CanonicalPersona
{
    public const ID = 'carol';

    public function __construct(
        private readonly AveragingLoserScenario $averagingLoser,
        private readonly OversizedPositionScenario $oversizedPosition,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function name(): string
    {
        return 'Carol — Averaging Loser';
    }

    public function email(): string
    {
        return 'carol@tradegenome.test';
    }

    public function description(): string
    {
        return 'Adds size into open losers and oversizes plan-violating entries. Substrate for AveragingLoserScenario and OversizedPositionScenario.';
    }

    public function scenariosFor(DeterministicClock $clock): array
    {
        return [
            $this->averagingLoser,
            $this->oversizedPosition,
        ];
    }
}
