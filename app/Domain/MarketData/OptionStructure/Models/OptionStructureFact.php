<?php

namespace App\Domain\MarketData\OptionStructure\Models;

use App\Domain\MarketData\OptionStructure\Enums\OptionFactType;
use Illuminate\Database\Eloquent\Model;

/**
 * A persisted option-structure fact (docs/option-structure-engine/03). Immutable once written, on the
 * `option.*` partition. Its own table so Price Structure's store is untouched (Rule 18).
 */
class OptionStructureFact extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fact_type' => OptionFactType::class,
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
