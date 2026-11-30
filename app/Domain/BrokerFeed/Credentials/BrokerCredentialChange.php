<?php

namespace App\Domain\BrokerFeed\Credentials;

use Illuminate\Database\Eloquent\Model;

/** Who changed which key and when; old → new last 4 characters, never a value. */
final class BrokerCredentialChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['slot', 'user_id', 'old_last4', 'new_last4', 'channel'];
}
