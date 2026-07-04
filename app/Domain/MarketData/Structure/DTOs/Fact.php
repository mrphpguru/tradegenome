<?php

namespace App\Domain\MarketData\Structure\DTOs;

use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Enums\FactType;

/**
 * The universal, immutable fact envelope every detector emits (docs/smc-engine-clasic/03 §2). Carries
 * where it formed (`formedAtIndex`) and when it became knowable (`confirmedAtIndex`) — the two clocks
 * that make the platform non-repainting and look-ahead-free. Holds no mutable state; lifecycle
 * transitions are separate facts (doc 05).
 */
final readonly class Fact
{
    /**
     * @param  string[]  $derivedFrom      fact ids of the lower-layer facts this was built from
     * @param  array<string,mixed>  $attributes  type-specific payload
     */
    public function __construct(
        public string $factId,
        public FactType $factType,
        public string $symbol,
        public string $timeframe,
        public int $formedAtIndex,
        public ?string $formedAtTs,
        public int $confirmedAtIndex,
        public ?string $confirmedAtTs,
        public ?Direction $direction,
        public PriceRef $priceRef,
        public array $attributes,
        public string $detector,
        public string $detectorVersion,
        public string $paramsVersion,
        public string $schemaVersion,
        public array $derivedFrom = [],
        public ?string $lifecycleOf = null,
        public ?string $derivationRunId = null,
    ) {}

    /** @return array<string,mixed> a row ready for the structure_facts table */
    public function toRow(): array
    {
        return [
            'fact_id' => $this->factId,
            'fact_type' => $this->factType->value,
            'symbol' => strtoupper($this->symbol),
            'timeframe' => $this->timeframe,
            'formed_at_index' => $this->formedAtIndex,
            'formed_at_ts' => $this->formedAtTs,
            'confirmed_at_index' => $this->confirmedAtIndex,
            'confirmed_at_ts' => $this->confirmedAtTs,
            'direction' => $this->direction?->value,
            'price_ref' => json_encode($this->priceRef->toArray(), JSON_THROW_ON_ERROR),
            'attributes' => json_encode($this->attributes, JSON_THROW_ON_ERROR),
            'layer' => $this->factType->layer(),
            'detector' => $this->detector,
            'detector_version' => $this->detectorVersion,
            'params_version' => $this->paramsVersion,
            'schema_version' => $this->schemaVersion,
            'lifecycle_of' => $this->lifecycleOf,
            'derivation_run_id' => $this->derivationRunId,
        ];
    }
}
