<?php

namespace App\Domain\Trades\Actions;

use App\Domain\Trades\Enums\TradeStatus;
use App\Domain\Trades\Models\Trade;
use App\Domain\Trades\Repositories\Contracts\TradeRepository;

final class CancelTradeAction
{
    public function __construct(
        private readonly TradeRepository $trades,
    ) {
    }

    public function __invoke(Trade $trade): Trade
    {
        return $this->trades->update($trade, [
            'status' => TradeStatus::Cancelled->value,
        ]);
    }
}
