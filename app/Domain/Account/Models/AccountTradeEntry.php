<?php

namespace App\Domain\Account\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountTradeEntry extends Model
{
    public const STAGE_FUNDING = 'funding';

    public const STAGE_LIQUIDATE = 'liquidate';

    protected $table = 'account_trade_entries';

    protected $fillable = ['user_id', 'trading_account_id', 'occurred_at', 'pair', 'stage', 'pnl', 'fee', 'position_id', 'broker_ref'];

    protected function casts(): array
    {
        return ['occurred_at' => 'immutable_datetime', 'pnl' => 'string', 'fee' => 'string'];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(TradingAccount::class, 'trading_account_id');
    }
}
