<?php

namespace App\Domain\MarketData\Identity\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One (exchange_segment, date) row declaring whether the market traded and its session
 * window. The basis for real gap detection — a fully-missing trading day is only knowable
 * against this calendar.
 */
class TradingCalendarDay extends Model
{
    protected $table = 'trading_calendar';

    protected $fillable = [
        'exchange_segment_id', 'date', 'is_trading_day', 'session_open', 'session_close',
        'special_session', 'source',
    ];

    protected function casts(): array
    {
        return ['date' => 'date', 'is_trading_day' => 'boolean'];
    }

    public function segment(): BelongsTo
    {
        return $this->belongsTo(ExchangeSegment::class, 'exchange_segment_id');
    }
}
