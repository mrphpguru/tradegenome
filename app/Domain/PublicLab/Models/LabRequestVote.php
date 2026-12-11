<?php

namespace App\Domain\PublicLab\Models;

use Illuminate\Database\Eloquent\Model;

class LabRequestVote extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['lab_test_request_id', 'visitor'];
}
