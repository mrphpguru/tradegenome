<?php

namespace App\Domain\Strategy\Repositories\Eloquent;

use App\Domain\Strategy\DTOs\StrategyVersionData;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Repositories\Contracts\StrategyVersionRepository;
use Carbon\CarbonImmutable;

final class EloquentStrategyVersionRepository implements StrategyVersionRepository
{
    public function create(StrategyVersionData $data, int $versionNumber, bool $activate = true): StrategyVersion
    {
        $payload = $data->toArray();
        $payload['version_number'] = $versionNumber;
        $payload['is_active']      = $activate;
        $payload['effective_from'] = $data->effectiveFrom ?? CarbonImmutable::now();

        return StrategyVersion::create($payload);
    }

    public function nextVersionNumber(int $strategyId): int
    {
        $current = StrategyVersion::query()
            ->where('strategy_id', $strategyId)
            ->max('version_number');

        return ((int) $current) + 1;
    }

    public function findActive(int $strategyId): ?StrategyVersion
    {
        return StrategyVersion::query()
            ->where('strategy_id', $strategyId)
            ->where('is_active', true)
            ->first();
    }

    public function deactivateAll(int $strategyId): int
    {
        return StrategyVersion::query()
            ->where('strategy_id', $strategyId)
            ->where('is_active', true)
            ->update(['is_active' => false]);
    }
}
