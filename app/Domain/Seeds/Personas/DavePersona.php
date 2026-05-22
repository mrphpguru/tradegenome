<?php

namespace App\Domain\Seeds\Personas;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Contracts\CanonicalPersona;

final class DavePersona implements CanonicalPersona
{
    public const ID = 'dave';

    public function id(): string
    {
        return self::ID;
    }

    public function name(): string
    {
        return 'Dave — Fearful Early Exit';
    }

    public function email(): string
    {
        return 'dave@tradegenome.test';
    }

    public function description(): string
    {
        return 'Exits winners well before target, often near entry. Sprint 1 ships the user; trading data lands in Sprint 2.';
    }

    public function scenariosFor(DeterministicClock $clock): array
    {
        return [];
    }
}
