<?php

namespace App\Domain\PublicLab\Models;

use Illuminate\Database\Eloquent\Model;

/** One visitor's "helpful" or "report" on a comment: once each. */
class LabCommentMark extends Model
{
    protected $fillable = ['lab_comment_id', 'visitor', 'kind'];

    protected $hidden = ['visitor'];
}
