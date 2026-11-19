<?php

namespace App\Domain\Account\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountBalanceSnapshot extends Model
{
    protected $table = 'account_balance_snapshots';

    protected $fillable = ['user_id', 'trading_account_id', 'as_of_date', 'balance', 'locked', 'available', 'read_at'];

    protected function casts(): array
    {
        return [
            'as_of_date' => 'date:Y-m-d',
            'read_at' => 'immutable_datetime',
            'balance' => 'string',
            'locked' => 'string',
            'available' => 'string',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(TradingAccount::class, 'trading_account_id');
    }
}
