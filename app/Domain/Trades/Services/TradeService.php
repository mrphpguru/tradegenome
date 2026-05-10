<?php

namespace App\Domain\Trades\Services;

use App\Domain\Trades\Actions\CancelTradeAction;
use App\Domain\Trades\Actions\ClosePositionAction;
use App\Domain\Trades\Actions\CreateTradeAction;
use App\Domain\Trades\DTOs\ClosePositionData;
use App\Domain\Trades\DTOs\TradeData;
use App\Domain\Trades\Models\Trade;
use Illuminate\Support\Facades\DB;

final class TradeService
{
    public function __construct(
        private readonly CreateTradeAction $createTrade,
        private readonly ClosePositionAction $closePosition,
        private readonly CancelTradeAction $cancelTrade,
    ) {
    }

    public function record(TradeData $data): Trade
    {
        return DB::transaction(fn (): Trade => ($this->createTrade)($data));
    }

    public function close(Trade $trade, ClosePositionData $data): Trade
    {
        return DB::transaction(fn (): Trade => ($this->closePosition)($trade, $data));
    }

    public function cancel(Trade $trade): Trade
    {
        return DB::transaction(fn (): Trade => ($this->cancelTrade)($trade));
    }
}
