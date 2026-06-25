<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\ArchetypeClassification;
use App\Domain\MarketData\DTOs\PrimitiveSet;

/**
 * Generic ordered-cascade classifier (MK-1_ARCHETYPE_ENGINE.md §5). Evaluates the registry's
 * definitions in order; the first whose condition holds wins, and the terminal `diffuse` always
 * matches last — so every PrimitiveSet resolves to exactly one archetype (MECE) and the function
 * is pure, deterministic, side-effect-free and reproducible. Hysteresis (θ_persist) is a consumer
 * concern (the live cockpit), never here. No archetype code is special-cased — adding one is a
 * registry edit only.
 */
final class ArchetypeClassifier
{
    public function __construct(private readonly ArchetypeRegistry $registry) {}

    public function classify(PrimitiveSet $p): ArchetypeClassification
    {
        $thresholds = $this->registry->thresholds();

        foreach ($this->registry->definitions() as $def) {
            if (! $def->matches($p, $thresholds)) {
                continue;
            }

            $surfaced = $def->activation === 'active'
                && $def->surfaceAs !== null
                && in_array($def->surfaceAs, ArchetypeRegistry::MVA_SURFACE_IDS, true);

            return new ArchetypeClassification(
                archetypeId: $def->id,
                surfaceId: $def->surfaceAs,
                surfaced: $surfaced,
                matchedOrder: $def->order,
                matchedRule: $def->id,
                tags: array_values(array_merge($def->tags, $this->contextTags($p, $thresholds))),
                classificationReason: $def->reasonFor($p, $thresholds),
                registryVersion: $this->registry->version(),
                thresholdsVersion: $this->registry->thresholdsVersion(),
                primitivesVersion: $p->primitivesVersion,
                bandConfigVersion: $p->bandConfigVersion,
            );
        }

        // Unreachable: the terminal definition always matches. Guard against a malformed registry
        // (no terminal) rather than returning null into a financial-context caller.
        throw new \LogicException('Archetype registry has no terminal definition — config-lint should have caught this.');
    }

    /**
     * Context tags that ride along every classification but never split the edge bucket in v1
     * (MK-1_ARCHETYPE_ENGINE.md §3) — DTE band and wall clarity.
     *
     * @return list<string>
     */
    private function contextTags(PrimitiveSet $p, array $thresholds): array
    {
        $tags = [];

        if ($p->dte !== null) {
            $tags[] = 'dte:'.match (true) {
                $p->dte <= 1 => '0-1',
                $p->dte <= 7 => '2-7',
                $p->dte <= 30 => '8-30',
                default => '30+',
            };
        }

        $tags[] = 'clarity:'.match (true) {
            $p->clarity === null => 'none',
            $p->clarity >= $thresholds['concentration_floor'] => 'sharp',
            default => 'smeared',
        };

        return $tags;
    }
}
