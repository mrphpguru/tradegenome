<?php

namespace App\Domain\MarketData\DTOs;

use Carbon\CarbonImmutable;

/**
 * The Primitive Layer v2 output for a single OptionChainCapture — a pure, deterministic
 * function of (capture, frozen baseline, primitives_version, band_config_version), per
 * docs/MK-1_PRIMITIVE_LAYER_V2.md §1–6. Honest-null contract: any primitive that cannot be
 * computed is null with a reason code in $reasons — never a fabricated value, never a throw.
 * The Archetype classifier (WS3) consumes this; cutoffs/zone-bounds live there, not here.
 *
 * Experimental multi-session primitives (gapPercentile, wall migration) are intentionally
 * absent / null in Phase 1 — they need ≥20 sessions and are added when that history exists.
 */
final class PrimitiveSet
{
    /**
     * @param  array<string, string>  $reasons  primitive-key => reason code for each null
     */
    public function __construct(
        public readonly string $underlying,
        public readonly int $captureId,
        public readonly CarbonImmutable $capturedAt,
        public readonly float $spot,
        // §1–2 directional, band-relative walls
        public readonly ?float $callWall,
        public readonly ?int $callWallOi,
        public readonly ?float $putWall,
        public readonly ?int $putWallOi,
        // §7 resolved band
        public readonly float $bandLow,
        public readonly float $bandHigh,
        public readonly int $bandCallStrikes,
        public readonly int $bandPutStrikes,
        public readonly string $bandReason,        // target | floor | cap
        // §3 band-relative concentration (wall clarity)
        public readonly ?float $concentrationCall,
        public readonly ?float $concentrationPut,
        public readonly ?float $clarity,
        // §4 spot position in the wall channel
        public readonly ?float $spotPos,
        public readonly bool $spotOutOfBand,
        // §5 gap width
        public readonly ?float $gap,
        public readonly ?float $gapMoneyness,
        public readonly ?string $gapTrendIntraday,  // narrow | widen | flat | null
        // §6 defending vs covering, per wall, vs the frozen open
        public readonly ?string $callWallIntent,    // defending | covering | neutral | null
        public readonly ?float $callWallDeltaOiRel,
        public readonly ?string $putWallIntent,
        public readonly ?float $putWallDeltaOiRel,
        public readonly bool $baselinePresent,
        // full-chain context primitives the cascade reads (all derivable now)
        public readonly ?int $dte,
        public readonly ?float $maxPain,
        public readonly ?float $maxPainDistance,
        public readonly ?float $pcr,
        // version stamps
        public readonly string $primitivesVersion,
        public readonly string $bandConfigVersion,
        public readonly array $reasons = [],
    ) {}

    public function reason(string $key): ?string
    {
        return $this->reasons[$key] ?? null;
    }

    /** Flat array for shadow-logging / execution stamping. */
    public function toArray(): array
    {
        return [
            'underlying' => $this->underlying,
            'capture_id' => $this->captureId,
            'captured_at' => $this->capturedAt->toIso8601String(),
            'spot' => $this->spot,
            'call_wall' => $this->callWall,
            'call_wall_oi' => $this->callWallOi,
            'put_wall' => $this->putWall,
            'put_wall_oi' => $this->putWallOi,
            'band_low' => $this->bandLow,
            'band_high' => $this->bandHigh,
            'band_call_strikes' => $this->bandCallStrikes,
            'band_put_strikes' => $this->bandPutStrikes,
            'band_reason' => $this->bandReason,
            'concentration_call' => $this->concentrationCall,
            'concentration_put' => $this->concentrationPut,
            'clarity' => $this->clarity,
            'spot_pos' => $this->spotPos,
            'spot_out_of_band' => $this->spotOutOfBand,
            'gap' => $this->gap,
            'gap_moneyness' => $this->gapMoneyness,
            'gap_trend_intraday' => $this->gapTrendIntraday,
            'call_wall_intent' => $this->callWallIntent,
            'call_wall_delta_oi_rel' => $this->callWallDeltaOiRel,
            'put_wall_intent' => $this->putWallIntent,
            'put_wall_delta_oi_rel' => $this->putWallDeltaOiRel,
            'baseline_present' => $this->baselinePresent,
            'dte' => $this->dte,
            'max_pain' => $this->maxPain,
            'max_pain_distance' => $this->maxPainDistance,
            'pcr' => $this->pcr,
            'primitives_version' => $this->primitivesVersion,
            'band_config_version' => $this->bandConfigVersion,
            'reasons' => $this->reasons,
        ];
    }
}
