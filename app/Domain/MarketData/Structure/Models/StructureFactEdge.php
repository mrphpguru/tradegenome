<?php

namespace App\Domain\MarketData\Structure\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One edge of the Structure Graph (docs/smc-engine-clasic/04): a higher-layer fact → the lower-layer
 * fact it was derived from. Stored explicitly so the graph is traversable both ways (provenance down,
 * cascade up).
 */
class StructureFactEdge extends Model
{
    protected $guarded = [];
}
