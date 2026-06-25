<?php

namespace App\Domain\MarketData\DTOs;

use Closure;

/**
 * One immutable archetype definition in the configurable registry (MK-1_ARCHETYPE_ENGINE.md §6,
 * MK-1_PHASE1_BUILD_PACKAGE.md §2). The classifier is a generic cascade evaluator over a list of
 * these — adding/retuning an archetype is a registry edit, zero classifier change.
 *
 * `condition` and `reason` are closures over (PrimitiveSet, resolved thresholds) so the cascade
 * is data-driven, not hardcoded in 50 places. `primitiveKeys` / `thresholdKeys` declare what the
 * condition references so the CI config-lint can prove every reference resolves (PrimitiveSet
 * property / config key) — a misconfig fails the build, not runtime.
 */
final class ArchetypeDefinition
{
    /**
     * @param  list<string>  $tags          static context tags emitted on match (e.g. ['defending'])
     * @param  list<string>  $primitiveKeys  PrimitiveSet properties the condition reads (lint target)
     * @param  list<string>  $thresholdKeys  threshold config keys the condition reads (lint target)
     * @param  Closure(PrimitiveSet, array<string, mixed>): bool  $condition
     * @param  Closure(PrimitiveSet, array<string, mixed>): string  $reason
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $gloss,
        public readonly int $order,
        public readonly bool $terminal,
        public readonly string $activation,   // active | shadow
        public readonly ?string $surfaceAs,    // MVA id surfaced as, or null (shadow-only)
        public readonly array $tags,
        public readonly array $primitiveKeys,
        public readonly array $thresholdKeys,
        public readonly Closure $condition,
        public readonly Closure $reason,
    ) {}

    public function matches(PrimitiveSet $p, array $thresholds): bool
    {
        return ($this->condition)($p, $thresholds);
    }

    public function reasonFor(PrimitiveSet $p, array $thresholds): string
    {
        return ($this->reason)($p, $thresholds);
    }
}
