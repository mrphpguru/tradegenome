<?php

namespace App\Domain\BrokerFeed\Credentials;

use Illuminate\Database\Eloquent\Model;

/** One API key slot's values, encrypted at rest (docs/api-work/19_BROKER_CONNECTIONS.md §2). Never sent to a browser. */
final class BrokerCredential extends Model
{
    protected $fillable = ['slot', 'fields', 'key_last4', 'updated_by'];

    protected $hidden = ['fields'];

    protected function casts(): array
    {
        return ['fields' => 'encrypted:array'];
    }
}
