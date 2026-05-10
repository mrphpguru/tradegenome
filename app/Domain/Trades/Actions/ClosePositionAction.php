<?php

namespace App\Domain\Trades\Actions;

use App\Domain\Trades\DTOs\ClosePositionData;
use App\Domain\Trades\Enums\TradeStatus;
use App\Domain\Trades\Models\Trade;
use App\Domain\Trades\Repositories\Contracts\TradeRepository;
use App\Domain\Trades\Support\PnlCalculator;

final class ClosePositionAction
{
    public function __construct(
        private readonly TradeRepository $trades,
    ) {
    }

    public function __invoke(Trade $trade, ClosePositionData $data): Trade
    {
        $pnl = PnlCalculator::calculate(
            side:       $trade->side,
            quantity:   (string) $trade->quantity,
            entryPrice: (string) $trade->entry_price,
            exitPrice:  $data->exitPrice,
        );

        return $this->trades->update($trade, [
            'exit_price' => $data->exitPrice,
            'pnl'        => $pnl,
            'status'     => TradeStatus::Closed->value,
            'closed_at'  => $data->closedAt,
        ]);
    }
}
