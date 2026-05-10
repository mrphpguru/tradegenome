<?php

namespace App\Domain\Strategy\Services;

use App\Domain\Strategy\Actions\CreateStrategyAction;
use App\Domain\Strategy\Actions\PublishVersionAction;
use App\Domain\Strategy\DTOs\StrategyData;
use App\Domain\Strategy\DTOs\StrategyVersionData;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Repositories\Contracts\StrategyRepository;
use Illuminate\Support\Facades\DB;

final class StrategyService
{
    public function __construct(
        private readonly CreateStrategyAction $createStrategy,
        private readonly PublishVersionAction $publishVersion,
        private readonly StrategyRepository $strategies,
    ) {
    }

    public function create(StrategyData $data): Strategy
    {
        return DB::transaction(fn (): Strategy => ($this->createStrategy)($data));
    }

    public function publishVersion(StrategyVersionData $data): StrategyVersion
    {
        return DB::transaction(fn (): StrategyVersion => ($this->publishVersion)($data));
    }

    public function archive(Strategy $strategy): Strategy
    {
        return DB::transaction(fn (): Strategy => $this->strategies->archive($strategy));
    }
}
