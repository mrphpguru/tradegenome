<?php

namespace App\Domain\AutoTrade\Models;

use Illuminate\Database\Eloquent\Model;

class AutoTradeSetting extends Model
{
    protected $fillable = ['user_id', 'scope', 'key', 'value', 'change_id'];

    protected $casts = ['value' => 'json'];
}
