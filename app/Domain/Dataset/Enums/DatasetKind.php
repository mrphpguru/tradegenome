<?php

namespace App\Domain\Dataset\Enums;

/**
 * The kind of market-data series a Dataset holds (Dataset Explorer context).
 * `option_chain`, `oi_derived`, and `future` are served today (Phase 3 readers);
 * `candle` lands with the historical store (Phase 5); `quote`/`tick` are declared
 * for the live + future KN-3 surfaces but not yet wired.
 */
enum DatasetKind: string
{
    case Candle      = 'candle';
    case OptionChain = 'option_chain';
    case OiDerived   = 'oi_derived';
    case Future      = 'future';
    case Quote       = 'quote';
    case Tick        = 'tick';

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
