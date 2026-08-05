<?php

namespace App\Domain\Dataset\Enums;

/**
 * Time granularity of a dataset (Dataset Explorer context). Intraday bar sizes carry
 * a fixed minute length; `per_capture` (option-chain snapshots) and `tick` have no
 * fixed bar and return null — coverage handles those kind-specifically (Phase 2).
 */
enum Granularity: string
{
    case M1         = 'm1';
    case M2         = 'm2';
    case M3         = 'm3';
    case M4         = 'm4';
    case M5         = 'm5';
    case M10        = 'm10';
    case M15        = 'm15';
    case M30        = 'm30';
    case H1         = 'h1';
    case H4         = 'h4';
    case D1         = 'd1';
    case PerCapture = 'per_capture';
    case Tick       = 'tick';

    /** Bar length in minutes, or null where there is no fixed bar (per_capture, tick, d1). */
    public function barLengthMinutes(): ?int
    {
        return match ($this) {
            self::M1  => 1,
            self::M2  => 2,
            self::M3  => 3,
            self::M4  => 4,
            self::M5  => 5,
            self::M10 => 10,
            self::M15 => 15,
            self::M30 => 30,
            self::H1  => 60,
            self::H4  => 240,
            default   => null,
        };
    }

    public function isIntraday(): bool
    {
        return $this->barLengthMinutes() !== null;
    }

    public function label(): string
    {
        return ucwords(str_replace('_', ' ', $this->value));
    }
}
