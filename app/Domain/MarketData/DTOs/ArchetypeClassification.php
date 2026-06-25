<?php

namespace App\Domain\MarketData\DTOs;

/**
 * The result of classifying one PrimitiveSet — a pure, deterministic, reproducible value.
 *
 * `archetypeId` is the fine-grained registered id that won the cascade (what gets stamped /
 * shadow-logged so the breaking/defending split accrues evidence). `surfaceId` is the MVA id it
 * surfaces as (null when shadow-only); `surfaced` is whether it may be shown today. All four
 * versions are carried so a stored capture is re-classifiable and historically interpretable:
 * registry + thresholds describe the taxonomy, primitives + bandConfig describe the inputs.
 */
final class ArchetypeClassification
{
    /**
     * @param  list<string>  $tags
     */
    public function __construct(
        public readonly string $archetypeId,
        public readonly ?string $surfaceId,
        public readonly bool $surfaced,
        public readonly int $matchedOrder,
        public readonly string $matchedRule,
        public readonly array $tags,
        public readonly string $classificationReason,
        public readonly string $registryVersion,
        public readonly string $thresholdsVersion,
        public readonly string $primitivesVersion,
        public readonly string $bandConfigVersion,
    ) {}

    public function toArray(): array
    {
        return [
            'archetype_id' => $this->archetypeId,
            'surface_id' => $this->surfaceId,
            'surfaced' => $this->surfaced,
            'matched_order' => $this->matchedOrder,
            'matched_rule' => $this->matchedRule,
            'tags' => $this->tags,
            'classification_reason' => $this->classificationReason,
            'registry_version' => $this->registryVersion,
            'thresholds_version' => $this->thresholdsVersion,
            'primitives_version' => $this->primitivesVersion,
            'band_config_version' => $this->bandConfigVersion,
        ];
    }
}
