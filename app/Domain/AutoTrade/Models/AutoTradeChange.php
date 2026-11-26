<?php

namespace App\Domain\AutoTrade\Models;

use Illuminate\Database\Eloquent\Model;

class AutoTradeChange extends Model
{
    public const APPLIED = 'applied';

    public const PENDING = 'pending';

    public const CANCELLED = 'cancelled';

    public const REPLACED = 'replaced';

    public const REFUSED = 'refused';

    protected $fillable = ['user_id', 'scope', 'key', 'old_value', 'new_value', 'to_default', 'direction', 'status', 'channel',
        'requested_at', 'effective_at', 'applied_at', 'note', 'prev_hash', 'hash'];

    protected $casts = [
        'old_value' => 'json',
        'new_value' => 'json',
        'to_default' => 'boolean',
        'requested_at' => 'immutable_datetime',
        'effective_at' => 'immutable_datetime',
        'applied_at' => 'immutable_datetime',
    ];
}
