<?php

namespace App\Domain\Strategy\Repositories\Contracts;

use App\Domain\Strategy\DTOs\StrategyVersionData;
use App\Domain\Strategy\Models\StrategyVersion;

interface StrategyVersionRepository
{
    public function create(StrategyVersionData $data, int $versionNumber, bool $activate = true): StrategyVersion;

    public function nextVersionNumber(int $strategyId): int;

    public function findActive(int $strategyId): ?StrategyVersion;

    public function deactivateAll(int $strategyId): int;
}
