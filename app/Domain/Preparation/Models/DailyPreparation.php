<?php

namespace App\Domain\Preparation\Models;

use App\Domain\Preparation\Enums\MarketBias;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DailyPreparation extends Model
{
    protected $table = 'daily_preparations';

    protected $fillable = [
        'user_id',
        'prep_date',
        'market_bias',
        'bias_confidence',
        'watchlist',
        'news_summary',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'prep_date'       => 'date:Y-m-d',
            'market_bias'     => MarketBias::class,
            'bias_confidence' => 'integer',
            'watchlist'       => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tradePlans(): HasMany
    {
        return $this->hasMany(TradePlan::class)->orderBy('created_at');
    }
}
