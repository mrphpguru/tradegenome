<?php

namespace App\Domain\Seeds\Sets;

use App\Domain\Seeds\Contracts\CanonicalPersona;
use App\Domain\Seeds\Contracts\CanonicalScenario;
use App\Domain\Seeds\Personas\AlicePersona;
use App\Domain\Seeds\Personas\BobPersona;
use App\Domain\Seeds\Personas\CarolPersona;
use App\Domain\Seeds\Personas\DavePersona;
use App\Domain\Seeds\Personas\EvePersona;
use App\Domain\Seeds\Personas\LegacyAnomalousTraderPersona;
use App\Domain\Seeds\Personas\LegacyCleanTraderPersona;
use App\Domain\Seeds\Scenarios\AveragingLoserScenario;
use App\Domain\Seeds\Scenarios\DisciplinedScalerScenario;
use App\Domain\Seeds\Scenarios\Legacy\LegacyAnomalousTraderScenario;
use App\Domain\Seeds\Scenarios\Legacy\LegacyCleanTraderScenario;
use App\Domain\Seeds\Scenarios\OversizedPositionScenario;
use App\Domain\Seeds\Scenarios\StrategyEvolutionScenario;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

final class SeedRegistry
{
    public const PERSONA_CLASSES = [
        AlicePersona::class,
        BobPersona::class,
        CarolPersona::class,
        DavePersona::class,
        EvePersona::class,
        LegacyCleanTraderPersona::class,
        LegacyAnomalousTraderPersona::class,
    ];

    public const SCENARIO_CLASSES = [
        AveragingLoserScenario::class,
        DisciplinedScalerScenario::class,
        OversizedPositionScenario::class,
        StrategyEvolutionScenario::class,
        LegacyCleanTraderScenario::class,
        LegacyAnomalousTraderScenario::class,
    ];

    public function __construct(private readonly Container $container)
    {
    }

    /** @return array<int, CanonicalPersona> */
    public function personas(): array
    {
        return array_map(
            fn (string $class): CanonicalPersona => $this->container->make($class),
            self::PERSONA_CLASSES,
        );
    }

    /** @return array<int, CanonicalScenario> */
    public function scenarios(): array
    {
        return array_map(
            fn (string $class): CanonicalScenario => $this->container->make($class),
            self::SCENARIO_CLASSES,
        );
    }

    public function personaById(string $id): CanonicalPersona
    {
        foreach ($this->personas() as $persona) {
            if ($persona->id() === $id) {
                return $persona;
            }
        }

        throw new InvalidArgumentException('Unknown persona: '.$id);
    }

    public function scenarioById(string $id): CanonicalScenario
    {
        foreach ($this->scenarios() as $scenario) {
            if ($scenario->id() === $id) {
                return $scenario;
            }
        }

        throw new InvalidArgumentException('Unknown scenario: '.$id);
    }
}
