<?php

namespace App\Domain\Seeds\Personas;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Domain\Seeds\Contracts\CanonicalPersona;

final class BobPersona implements CanonicalPersona
{
    public const ID = 'bob';

    public function id(): string
    {
        return self::ID;
    }

    public function name(): string
    {
        return 'Bob — Revenge Re-entry';
    }

    public function email(): string
    {
        return 'bob@tradegenome.test';
    }

    public function description(): string
    {
        return 'Re-enters quickly after a losing exit, often into the same setup. Sprint 1 ships the user; trading data lands in Sprint 2.';
    }

    public function scenariosFor(DeterministicClock $clock): array
    {
        return [];
    }
}
