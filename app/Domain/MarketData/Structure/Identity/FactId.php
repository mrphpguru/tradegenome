<?php

namespace App\Domain\MarketData\Structure\Identity;

use App\Domain\MarketData\Structure\DTOs\PriceRef;
use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Enums\FactType;

/**
 * Deterministic content-hash identity for a fact (docs/smc-engine-clasic/03 §4). The id hashes the
 * identifying tuple — type, scope, where it formed, direction, price geometry, and the detector +
 * params versions — so the same input at the same versions always yields the same id (idempotent
 * writes, safe rebuilds), and any version change yields a new id (coexistence, no overwrite).
 */
final class FactId
{
    public static function for(
        FactType $type,
        string $symbol,
        string $timeframe,
        int $formedAtIndex,
        ?Direction $direction,
        PriceRef $priceRef,
        string $detectorVersion,
        string $paramsVersion,
        ?string $lifecycleOf = null,
    ): string {
        $tuple = [
            'type' => $type->value,
            'symbol' => strtoupper($symbol),
            'timeframe' => $timeframe,
            'formed_at_index' => $formedAtIndex,
            'direction' => $direction?->value ?? 'none',
            'price_ref' => $priceRef->toArray(),
            // Lifecycle facts (fill/mitigation/invalidation) are identified by their target too, so two
            // transitions of different structures on the same bar can't collide.
            'lifecycle_of' => $lifecycleOf ?? 'none',
            'detector_version' => $detectorVersion,
            'params_version' => $paramsVersion,
        ];

        return hash('sha256', json_encode($tuple, JSON_THROW_ON_ERROR));
    }
}
