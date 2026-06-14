<?php

namespace App\Domain\Validation\Enums;

/**
 * How often a strategy is expected to trade (Strategy Thesis, Step 0.1). A cost decision (a
 * scalper pays brokerage/STT/slippage hundreds of times) and a drift alarm — expected vs
 * actual frequency is an early "this isn't the strategy I tested" signal.
 */
enum TradeFrequency: string
{
    case Scalping = 'scalping';
    case Intraday = 'intraday';
    case Swing = 'swing';
    case Positional = 'positional';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
