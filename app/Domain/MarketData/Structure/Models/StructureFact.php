<?php

namespace App\Domain\MarketData\Structure\Models;

use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Enums\FactType;
use Illuminate\Database\Eloquent\Model;

/**
 * A persisted structure fact (docs/smc-engine-clasic/06, 18). Immutable in normal operation — written
 * once by the FactWriter, never updated in place. Reads go through the StructureQueryEngine, not this
 * model directly.
 */
class StructureFact extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fact_type' => FactType::class,
            'direction' => Direction::class,
            'price_ref' => 'array',
            'attributes' => 'array',
            'formed_at_index' => 'integer',
            'confirmed_at_index' => 'integer',
            'layer' => 'integer',
            'formed_at_ts' => 'datetime',
            'confirmed_at_ts' => 'datetime',
        ];
    }
}
