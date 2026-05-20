<?php

namespace App\Domain\Seeds\Contracts;

use App\Domain\Seeds\Clock\DeterministicClock;
use App\Models\User;

interface CanonicalScenario
{
    public function id(): string;

    public function description(): string;

    /** @return array<int, array{type: string, min_count: int}> */
    public function expectedSignals(): array;

    /** @return array<int, array{key: string, approximate_value: mixed}> */
    public function expectedMetrics(): array;

    /** @return array<int, string> */
    public function tags(): array;

    public function build(User $user, DeterministicClock $clock): void;
}
