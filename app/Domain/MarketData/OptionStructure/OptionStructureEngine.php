<?php

namespace App\Domain\MarketData\OptionStructure;

use App\Domain\Engine\Contracts\Engine;
use App\Domain\Engine\EngineManifest;

/**
 * Option Structure as Engine #2 on the platform (docs/option-structure-engine/00_ENGINE_MANIFEST.md;
 * docs/engine-platform). Step 3 · Option Phase 0 — the engine registers, declares its namespace and
 * Manifest, and becomes discoverable. **No detectors and no facts yet** (Phase 1 wraps PrimitiveBuilder).
 * The Manifest below therefore *declares* the planned fact types / detectors / conditions; they become
 * real in Phase 1 without changing this declaration. This proves the platform accepts a second,
 * structurally different engine additively, with zero change to Engine #1.
 */
final class OptionStructureEngine implements Engine
{
    public function namespace(): string
    {
        return 'option';
    }

    public function manifest(): EngineManifest
    {
        return new EngineManifest(
            namespace: 'option',
            name: 'Option Structure',
            input: 'option-chain captures',
            atom: 'capture',
            cadence: 'capture cadence (5-min)',
            scopeKey: ['underlying', 'series', 'cadence'],
            layers: ['primitive', 'dynamics', 'archetype'],
            // Declared now; emitted in Phase 1 (wrapping PrimitiveBuilder + the MK-1 archetype cascade).
            factTypes: [
                'option.call_wall', 'option.put_wall', 'option.band', 'option.concentration',
                'option.spot_position', 'option.gap', 'option.max_pain', 'option.pcr', 'option.dte',
                'option.wall_migration', 'option.wall_intent', 'option.gap_trend', 'option.spot_cross',
                'option.wall_broken', 'option.archetype',
            ],
            detectors: ['PrimitiveDetector', 'DynamicsDetector', 'ArchetypeClassifier'],
            versionAxes: ['primitives', 'band_config', 'detector', 'classifier', 'fact_type', 'schema'],
            storePartition: '(underlying, series, cadence)',
            publishedConditions: [
                'Option.AtSupport', 'Option.AtResistance', 'Option.Pinned', 'Option.Compression',
                'Option.Expansion', 'Option.CallWallBuilding', 'Option.PutWallDefending',
                'Option.GapNarrowing', 'Option.GapWidening', 'Option.SpotCrossedWall', 'Option.PcrExtreme',
            ],
        );
    }
}
