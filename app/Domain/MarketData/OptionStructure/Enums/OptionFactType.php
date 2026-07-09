<?php

namespace App\Domain\MarketData\OptionStructure\Enums;

/**
 * The Layer-1 (primitive) option fact types emitted in Phase 1 (docs/option-structure-engine/01). Each
 * corresponds to one PrimitiveBuilder output group; together they carry every primitive value so the
 * Primitive Snapshot round-trips exactly (Snapshot Parity, Rule 19). Later phases add
 * `option.wall_migration` / `option.archetype` etc.
 */
enum OptionFactType: string
{
    case CallWall = 'option.call_wall';
    case PutWall = 'option.put_wall';
    case Band = 'option.band';
    case Concentration = 'option.concentration';
    case SpotPosition = 'option.spot_position';
    case Gap = 'option.gap';
    case MaxPain = 'option.max_pain';
    case Pcr = 'option.pcr';
    case Dte = 'option.dte';

    // Layer 2 · Dynamics (derived from Primary Facts only — Rule 20).
    case WallMigration = 'option.wall_migration';
    case SpotCross = 'option.spot_cross';

    // Layer 3 · Archetype (a deterministic classification over facts only — Rule 22).
    case Archetype = 'option.archetype';

    public function layer(): int
    {
        return match ($this) {
            self::Archetype => 3,
            self::WallMigration, self::SpotCross => 2,
            default => 1,
        };
    }

    public function detector(): string
    {
        return match ($this->layer()) {
            3 => 'archetype',
            2 => 'dynamics',
            default => 'primitive',
        };
    }
}
