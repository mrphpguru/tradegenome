<?php

namespace App\Domain\Validation\Library\Enums;

/**
 * The computed tier of a library entry (docs/strategy-lab/strategy-factory/
 * 00_STRATEGY_LIBRARY_ARCHITECTURE.md §4). ALWAYS computed at read time by CapabilityResolver,
 * never stored (ADR-003). An entry migrates upward automatically as engines/data grow.
 */
enum LibraryTier: string
{
    case Deployable = 'deployable';     // an engine can run it AND the warehouse has data
    case Reference = 'reference';       // an engine can run it, but no data yet
    case Encyclopedia = 'encyclopedia'; // no engine can run it yet — learn-only

    public function label(): string
    {
        return match ($this) {
            self::Deployable => 'Deployable',
            self::Reference => 'Reference',
            self::Encyclopedia => 'Encyclopedia',
        };
    }

    /** Whether the tier permits cloning into the Lab (Reference lands on the Lab's "awaiting data" state). */
    public function isCloneable(): bool
    {
        return $this === self::Deployable || $this === self::Reference;
    }
}
