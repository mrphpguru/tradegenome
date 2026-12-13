<?php

namespace App\Domain\PublicLab\Models;

use Illuminate\Database\Eloquent\Model;

/** A creator asking to claim a lab page made from their video or post (doc 111 §10.16). Seen only by the owner. */
class LabCreatorClaim extends Model
{
    protected $fillable = ['strategy_key', 'name', 'profile_url', 'email', 'message', 'visitor', 'status'];

    protected $hidden = ['visitor', 'email'];
}
