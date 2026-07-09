<?php

namespace App\Domain\MarketData\OptionStructure\Emitters;

/**
 * The envelope context an emitter needs — scope, capture position, versions (docs/option-structure-
 * engine/02). Everything an emitter is allowed to know beyond the snapshot itself.
 */
final readonly class EmitContext
{
    public function __construct(
        public string $underlying,
        public ?string $series,
        public string $cadence,
        public int $formedAtIndex,
        public ?string $formedAtTs,
        public string $primitivesVersion,
        public string $bandConfigVersion,
        public string $schemaVersion,
        public ?string $derivationRunId = null,
    ) {}
}
