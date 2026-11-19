<?php

namespace App\Domain\Account\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TradingAccount extends Model
{
    protected $table = 'trading_accounts';

    protected $fillable = ['user_id', 'broker', 'product', 'currency', 'name', 'external_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(AccountTransaction::class);
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(AccountBalanceSnapshot::class);
    }
}
