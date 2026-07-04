<?php

namespace App\Domain\MarketData\OptionStructure\Facts;

use App\Domain\MarketData\OptionStructure\Enums\OptionFactType;

/**
 * An option-structure fact envelope (docs/option-structure-engine/01). Mirrors the shared substrate
 * envelope for the `option.*` partition. Carries no mathematics — it is a packaged PrimitiveBuilder
 * output. Versions are the primitive/band-config versions the PrimitiveSet already stamped (Rule 19).
 */
final readonly class OptionFact
{
    public function __construct(
        public string $factId,
        public OptionFactType $factType,
        public string $underlying,
        public ?string $series,
        public string $cadence,
        public int $formedAtIndex,
        public ?string $formedAtTs,
        public int $confirmedAtIndex,
        public ?string $confirmedAtTs,
        public ?array $priceRef,
        public array $attributes,
        public string $primitivesVersion,
        public string $bandConfigVersion,
        public string $schemaVersion,
        public ?string $direction = null,
        public array $derivedFrom = [],
        public ?string $derivationRunId = null,
    ) {}

    /** @return array<string,mixed> a row for option_structure_facts */
    public function toRow(): array
    {
        return [
            'fact_id' => $this->factId,
            'fact_type' => $this->factType->value,
            'underlying' => $this->underlying,
            'series' => $this->series,
            'cadence' => $this->cadence,
            'formed_at_index' => $this->formedAtIndex,
            'formed_at_ts' => $this->formedAtTs,
            'confirmed_at_index' => $this->confirmedAtIndex,
            'confirmed_at_ts' => $this->confirmedAtTs,
            'direction' => $this->direction,
            'price_ref' => $this->priceRef !== null ? json_encode($this->priceRef, JSON_THROW_ON_ERROR) : null,
            'attributes' => json_encode($this->attributes, JSON_THROW_ON_ERROR),
            'layer' => $this->factType->layer(),
            'detector' => $this->factType->layer() === 1 ? 'primitive' : 'dynamics',
            'primitives_version' => $this->primitivesVersion,
            'band_config_version' => $this->bandConfigVersion,
            'schema_version' => $this->schemaVersion,
            'lifecycle_of' => null,
            'derivation_run_id' => $this->derivationRunId,
        ];
    }
}
