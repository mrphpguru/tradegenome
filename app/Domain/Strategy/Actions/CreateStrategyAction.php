<?php

namespace App\Domain\Strategy\Actions;

use App\Domain\Strategy\DTOs\StrategyData;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Repositories\Contracts\StrategyRepository;

final class CreateStrategyAction
{
    public function __construct(
        private readonly StrategyRepository $strategies,
    ) {
    }

    public function __invoke(StrategyData $data): Strategy
    {
        return $this->strategies->create($data);
    }
}
