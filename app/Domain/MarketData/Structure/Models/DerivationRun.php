<?php

namespace App\Domain\MarketData\Structure\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One versioned detection pass over a range (docs/smc-engine-clasic/14). Provenance for how facts got
 * into the store; every fact points back to its run.
 */
class DerivationRun extends Model
{
    protected $table = 'structure_derivation_runs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'versions' => 'array',
            'from_index' => 'integer',
            'to_index' => 'integer',
            'fact_count' => 'integer',
        ];
    }
}
