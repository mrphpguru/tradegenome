<?php

namespace App\Domain\Engine;

/**
 * An engine's static self-description (docs/engine-platform/00_ENGINE_MANIFEST.md) — the twelve
 * frozen fields every deterministic fact engine declares. Consumers (UTQL, the Validation Lab, the
 * Strategy Builder) read the Manifest, never the engine's internals. Adding an engine = filling this
 * in, not inventing a new shape. Purely declarative — carries no behaviour and no data.
 */
final readonly class EngineManifest
{
    /**
     * @param  string[]  $scopeKey             how facts are partitioned, e.g. ['symbol','timeframe']
     * @param  string[]  $layers               the ordered detection layers
     * @param  string[]  $factTypes            the namespaced fact types it emits
     * @param  string[]  $detectors            one per fact-producing rule
     * @param  string[]  $versionAxes          the version stamps its facts carry
     * @param  string[]  $publishedConditions  the query conditions consumers may ask
     */
    public function __construct(
        public string $namespace,
        public string $name,
        public string $input,
        public string $atom,
        public string $cadence,
        public array $scopeKey,
        public array $layers,
        public array $factTypes,
        public array $detectors,
        public array $versionAxes,
        public string $storePartition,
        public array $publishedConditions,
    ) {}

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'namespace' => $this->namespace,
            'name' => $this->name,
            'input' => $this->input,
            'atom' => $this->atom,
            'cadence' => $this->cadence,
            'scope_key' => $this->scopeKey,
            'layers' => $this->layers,
            'fact_types' => $this->factTypes,
            'detectors' => $this->detectors,
            'version_axes' => $this->versionAxes,
            'store_partition' => $this->storePartition,
            'published_conditions' => $this->publishedConditions,
        ];
    }
}
