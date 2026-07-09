<?php

namespace App\Domain\MarketData\Structure\Enums;

/**
 * The registered price-structure fact types (docs/smc-engine-clasic/03 §5). Namespaced by layer;
 * `layer()` derives the layer from the namespace so the detection chain and store stay generic over
 * types. MVP registers the Layer-1 swing types; higher layers add cases as they land — additive,
 * never a reshape.
 */
enum FactType: string
{
    case SwingHigh = 'swing.high';
    case SwingLow = 'swing.low';
    case StructureBos = 'structure.bos';
    case StructureChoch = 'structure.choch';
    case ImbalanceFvg = 'imbalance.fvg';
    case ImbalanceFill = 'imbalance.fill';
    case OrderflowOrderBlock = 'orderflow.order_block';
    case OrderflowMitigation = 'orderflow.mitigation';
    case OrderflowInvalidation = 'orderflow.invalidation';

    public function layer(): int
    {
        return match (true) {
            str_starts_with($this->value, 'swing.') => 1,
            str_starts_with($this->value, 'structure.') => 2,
            str_starts_with($this->value, 'liquidity.') => 3,
            str_starts_with($this->value, 'imbalance.') => 4,
            str_starts_with($this->value, 'orderflow.') => 5,
            default => 0,
        };
    }
}
