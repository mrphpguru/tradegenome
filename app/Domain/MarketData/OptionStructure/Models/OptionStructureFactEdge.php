<?php

namespace App\Domain\MarketData\OptionStructure\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One edge of the Option Structure Graph (docs/option-structure-engine/03): a Dynamics fact → the
 * Primary Fact it derived from. Provenance + the evidence of Rule 20 (Derived Facts Only).
 */
class OptionStructureFactEdge extends Model
{
    protected $guarded = [];
}
