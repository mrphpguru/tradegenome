<?php

namespace App\Domain\Dataset\Enums;

/**
 * Exchange segment a dataset belongs to (Dataset Explorer context). Mirrors the
 * `exchange` column already used across the MD-2 option-chain warehouse.
 */
enum Segment: string
{
    case NseFo = 'nse_fo';
    case BseFo = 'bse_fo';
    case McxFo = 'mcx_fo';

    public function label(): string
    {
        return strtoupper(str_replace('_', ' ', $this->value));
    }
}
