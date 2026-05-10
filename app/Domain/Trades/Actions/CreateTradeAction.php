<?php

namespace App\Domain\Trades\Actions;

use App\Domain\Trades\DTOs\TradeData;
use App\Domain\Trades\Models\Trade;
use App\Domain\Trades\Repositories\Contracts\TradeRepository;

final class CreateTradeAction
{
    public function __construct(
        private readonly TradeRepository $trades,
    ) {
    }

    public function __invoke(TradeData $data): Trade
    {
        return $this->trades->create($data);
    }
}
