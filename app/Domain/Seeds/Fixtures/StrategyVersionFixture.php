<?php

namespace App\Domain\Seeds\Fixtures;

use App\Domain\Seeds\Support\ProvenanceRecorder;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use Carbon\CarbonImmutable;

final class StrategyVersionFixture
{
    public function __construct(private readonly ProvenanceRecorder $recorder)
    {
    }

    public function create(
        Strategy $strategy,
        int $versionNumber,
        string $scenario,
        string $persona,
        ?string $entryRules = null,
        ?string $exitRules = null,
        ?string $riskRules = null,
        ?string $timeframe = null,
        ?array $markets = null,
        ?string $notes = null,
        bool $isActive = true,
        ?CarbonImmutable $effectiveFrom = null,
        array $payload = [],
    ): StrategyVersion {
        $version = StrategyVersion::query()->create([
            'strategy_id'    => $strategy->id,
            'version_number' => $versionNumber,
            'entry_rules'    => $entryRules,
            'exit_rules'     => $exitRules,
            'risk_rules'     => $riskRules,
            'timeframe'      => $timeframe,
            'markets'        => $markets,
            'notes'          => $notes,
            'is_active'      => $isActive,
            'effective_from' => $effectiveFrom,
            'created_at'     => $effectiveFrom,
            'updated_at'     => $effectiveFrom,
        ]);

        $this->recorder->record($version, $scenario, $persona, $payload, $effectiveFrom);

        return $version;
    }
}
