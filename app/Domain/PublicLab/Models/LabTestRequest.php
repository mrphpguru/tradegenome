<?php

namespace App\Domain\PublicLab\Models;

use App\Domain\PublicLab\Enums\LabRequestStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LabTestRequest extends Model
{
    protected $fillable = ['url', 'credit_name', 'visitor', 'status', 'votes'];

    protected $hidden = ['visitor'];

    protected function casts(): array
    {
        return ['status' => LabRequestStatus::class, 'votes' => 'integer'];
    }

    public function voteRows(): HasMany
    {
        return $this->hasMany(LabRequestVote::class);
    }
}
