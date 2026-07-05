<?php

namespace App\Domain\MarketData\OptionStructure\Pipeline;

use App\Domain\MarketData\DTOs\PrimitiveSet;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use App\Domain\MarketData\OptionStructure\Archetype\ArchetypeDetector;
use App\Domain\MarketData\OptionStructure\Emitters\EmitContext;
use App\Domain\MarketData\OptionStructure\Emitters\PrimitiveFactEmission;
use App\Domain\MarketData\OptionStructure\Dynamics\DynamicsDetector;
use App\Domain\MarketData\OptionStructure\Facts\PrimitiveSnapshot;
use App\Domain\MarketData\OptionStructure\Store\OptionFactWriter;
use App\Domain\MarketData\Services\PrimitiveBuilder;

/**
 * The ONE canonical detector chain (docs/option-structure-engine/12; orchestration). Live capture and
 * historical backfill both call this — there is no alternate code path. Given a capture (or an
 * already-built PrimitiveSet) it runs the frozen layer order and persists every fact:
 *
 *   PrimitiveBuilder → Primary Facts → Dynamics → Archetype.
 *
 * Thin by design: it only coordinates execution order and persistence — no business logic lives here
 * (each layer's meaning lives in its detector). Determinism, immutability and no-look-ahead are the
 * detectors'; running them in order is this class's whole job. Idempotent: re-running a capture writes
 * no new facts (content-hash ids).
 */
final class OptionStructurePipeline
{
    public function __construct(
        private readonly PrimitiveBuilder $builder,
        private readonly PrimitiveFactEmission $primary,
        private readonly DynamicsDetector $dynamics,
        private readonly ArchetypeDetector $archetype,
        private readonly OptionFactWriter $writer,
    ) {}

    /**
     * Build the PrimitiveSet from a capture (Layer 1 source), then run the canonical chain. The
     * EmitContext is derived here so the fact versions always match the PrimitiveBuilder that produced
     * them — the caller supplies only WHERE/WHEN (scope + the capture's ordinal), never the versions.
     */
    public function runCapture(OptionChainCapture $capture, ?OptionChainDailyBaseline $baseline, int $formedAtIndex, string $cadence = 'oc5m'): array
    {
        $ps = $this->builder->build($capture, $baseline);

        $ctx = new EmitContext(
            underlying: (string) $capture->underlying,
            series: $capture->expiry_date?->format('Y-m-d'),
            cadence: $cadence,
            formedAtIndex: $formedAtIndex,
            formedAtTs: $capture->captured_at?->toDateTimeString(),
            primitivesVersion: $ps->primitivesVersion,
            bandConfigVersion: $ps->bandConfigVersion,
            schemaVersion: '1',
        );

        return $this->run($ps, $ctx);
    }

    /**
     * Run the canonical chain over an already-built PrimitiveSet (the Layer-1 output).
     *
     * @return array{primary:int,dynamics:int,archetype:int}
     */
    public function run(PrimitiveSet $ps, EmitContext $ctx): array
    {
        $primary = $this->writer->write($this->primary->emit(PrimitiveSnapshot::fromPrimitiveSet($ps), $ctx));
        $dynamics = $this->writer->write($this->dynamics->detect($ctx));

        $archetype = $this->archetype->detect($ctx);
        $archetypeWritten = $archetype !== null ? $this->writer->write([$archetype]) : 0;

        return ['primary' => $primary, 'dynamics' => $dynamics, 'archetype' => $archetypeWritten];
    }
}
