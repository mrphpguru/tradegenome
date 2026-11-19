<?php

namespace App\Domain\Account\Models;

use App\Domain\Account\Enums\TransactionKind;
use App\Domain\Account\Enums\TransactionSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountTransaction extends Model
{
    protected $table = 'account_transactions';

    protected $fillable = ['user_id', 'trading_account_id', 'occurred_at', 'kind', 'amount', 'source', 'broker_reason',
        'dedup_key', 'note'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'kind' => TransactionKind::class,
            'source' => TransactionSource::class,
            'amount' => 'string',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(TradingAccount::class, 'trading_account_id');
    }
}
