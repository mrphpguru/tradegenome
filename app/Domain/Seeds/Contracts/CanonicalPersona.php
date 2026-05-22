<?php

namespace App\Domain\Seeds\Contracts;

use App\Domain\Seeds\Clock\DeterministicClock;

interface CanonicalPersona
{
    public function id(): string;

    public function name(): string;

    public function email(): string;

    public function description(): string;

    /** @return array<int, CanonicalScenario> */
    public function scenariosFor(DeterministicClock $clock): array;
}
