<?php

namespace App\Domain\MarketData\OptionStructure\Facts;

use App\Domain\MarketData\OptionStructure\Enums\OptionFactType;

/**
 * Deterministic content-hash identity for an option fact (docs/option-structure-engine/07). Same
 * mechanism as the price-structure `FactId` (a parallel hasher so Price Structure code is untouched,
 * Rule 18). Hashes the identifying tuple incl. the primitive + band-config versions, so recomputing at
 * the same versions is idempotent and a version change yields a coexisting new id.
 */
final class OptionFactId
{
    public static function for(
        OptionFactType $type,
        string $underlying,
        ?string $series,
        string $cadence,
        int $formedAtIndex,
        ?array $priceRef,
        string $primitivesVersion,
        string $bandConfigVersion,
        ?string $direction = null,
    ): string {
        $tuple = [
            'type' => $type->value,
            'underlying' => strtoupper($underlying),
            'series' => $series ?? 'none',
            'cadence' => $cadence,
            'formed_at_index' => $formedAtIndex,
            'direction' => $direction ?? 'none',
            'price_ref' => $priceRef,
            'primitives_version' => $primitivesVersion,
            'band_config_version' => $bandConfigVersion,
        ];

        return hash('sha256', json_encode($tuple, JSON_THROW_ON_ERROR));
    }
}
