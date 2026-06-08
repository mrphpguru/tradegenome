<?php

namespace App\Domain\BrokerFeed\Models;

use App\Domain\BrokerFeed\Enums\BrokerProvider;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BrokerSession extends Model
{
    protected $table = 'broker_sessions';

    protected $fillable = [
        'user_id',
        'provider',
        'client_code',
        'jwt_token',
        'refresh_token',
        'feed_token',
        'status',
        'issued_at',
        'expires_at',
        'last_error',
    ];

    protected $hidden = [
        'jwt_token',
        'refresh_token',
        'feed_token',
    ];

    protected function casts(): array
    {
        return [
            'provider'      => BrokerProvider::class,
            'status'        => BrokerSessionStatus::class,
            'jwt_token'     => 'encrypted',
            'refresh_token' => 'encrypted',
            'feed_token'    => 'encrypted',
            'issued_at'     => 'datetime',
            'expires_at'    => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * SmartAPI sessions are valid for the trading day. "Fresh" means active
     * and issued today; mid-day expiry is caught by 401-driven re-auth when
     * the data slices (SA-2+) actually call the API.
     */
    public function isFresh(): bool
    {
        return $this->status === BrokerSessionStatus::Active
            && $this->issued_at !== null
            && $this->issued_at->isSameDay(now());
    }
}
