<?php

namespace App\Domain\Seeds\Fixtures;

use App\Domain\Seeds\Support\ProvenanceRecorder;
use App\Domain\Strategy\Models\Strategy;
use App\Models\User;
use Carbon\CarbonImmutable;

final class StrategyFixture
{
    public function __construct(private readonly ProvenanceRecorder $recorder)
    {
    }

    public function create(
        User $user,
        string $name,
        string $scenario,
        string $persona,
        ?string $description = null,
        ?CarbonImmutable $createdAt = null,
        array $payload = [],
    ): Strategy {
        $strategy = Strategy::query()->create([
            'user_id'     => $user->id,
            'name'        => $name,
            'description' => $description,
            'created_at'  => $createdAt,
            'updated_at'  => $createdAt,
        ]);

        $this->recorder->record($strategy, $scenario, $persona, $payload, $createdAt);

        return $strategy;
    }
}
