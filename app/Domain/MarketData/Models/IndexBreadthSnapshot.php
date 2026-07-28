<?php

namespace App\Domain\MarketData\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One advance/decline breadth reading for an index basket at an instant (MF-23). Global reference
 * data — no user_id. Raw facts only; trend/percentile derive on read.
 */
class IndexBreadthSnapshot extends Model
{
    protected $fillable = ['index_key', 'snapshot_at', 'advances', 'declines', 'unchanged', 'quoted', 'total'];

    protected function casts(): array
    {
        return [
            'snapshot_at' => 'datetime',
            'advances' => 'integer', 'declines' => 'integer', 'unchanged' => 'integer',
            'quoted' => 'integer', 'total' => 'integer',
        ];
    }
}
