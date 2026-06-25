<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\ArchetypeDefinition;
use App\Domain\MarketData\DTOs\PrimitiveSet;

/**
 * Code-as-config archetype registry (MK-1_ARCHETYPE_ENGINE.md §6, build-package §2). The single
 * source of truth for the eight market-structure archetypes and the ordered cascade the
 * classifier evaluates. Version-controlled and PR-reviewable rather than a DB table (Phase 1);
 * runtime editing is deferred to Phase 3.
 *
 * Phase-1 activation (MK-1_ARCHETYPE_VALIDATION.md §9): all 8 ids are registered, append-only.
 * The MVA surface set is {diffuse, at_support, at_resistance, compression}; the covering vs
 * defending split rides as a TAG, not a separate surfaced archetype. `expansion`/`pinned` and
 * `compression` are shadow-only until the data earns them (expansion/pinned need multi-session
 * history; compression activates at ≥20 sessions once a gap-percentile baseline exists).
 *
 * Cardinal rule: ids are append-only and never repurposed — historical stamps must stay valid.
 */
final class ArchetypeRegistry
{
    public const VERSION = 'reg-v1';

    /** Append-only id set. The config-lint asserts the live definitions match this exactly. */
    public const REGISTERED_IDS = [
        'pinned', 'roof_breaking', 'shelf_breaking', 'resistance_roof',
        'support_shelf', 'compression', 'expansion', 'diffuse',
    ];

    /** The four MVA outcomes the cascade may surface as (covering/defending collapse into these). */
    public const MVA_SURFACE_IDS = ['diffuse', 'at_support', 'at_resistance', 'compression'];

    public function version(): string
    {
        return self::VERSION;
    }

    public function thresholds(): array
    {
        return config('marketdata.primitives.thresholds');
    }

    public function thresholdsVersion(): string
    {
        return (string) config('marketdata.primitives.thresholds.version');
    }

    /**
     * The cascade, in evaluation order (first match wins; the terminal always matches last).
     * Expiry overrides everything (pinned first); breaking states rank above intact states
     * (a failing level is more decision-relevant than a holding one).
     *
     * @return list<ArchetypeDefinition>
     */
    public function definitions(): array
    {
        $defs = [
            new ArchetypeDefinition(
                id: 'pinned', label: 'Pinned', gloss: 'Near expiry, pinned to a max-pain magnet with tight static walls.',
                order: 1, terminal: false, activation: 'shadow', surfaceAs: null, tags: [],
                primitiveKeys: ['dte', 'maxPainDistance', 'spot', 'callWall', 'putWall'],
                thresholdKeys: ['pin_dte_max', 'theta_pin'],
                condition: fn (PrimitiveSet $p, array $t): bool => $p->dte !== null && $p->dte <= $t['pin_dte_max']
                    && $p->maxPainDistance !== null && $p->spot > 0.0
                    && ($p->maxPainDistance / $p->spot) < $t['theta_pin']
                    && $p->callWall !== null && $p->putWall !== null,
                reason: fn (PrimitiveSet $p, array $t): string => sprintf(
                    'dte %s ≤ %d and max-pain distance %.4f of spot < %.4f → pinned to magnet',
                    $p->dte, $t['pin_dte_max'], $p->maxPainDistance !== null && $p->spot > 0 ? $p->maxPainDistance / $p->spot : 0, $t['theta_pin'],
                ),
            ),
            new ArchetypeDefinition(
                id: 'roof_breaking', label: 'Roof breaking', gloss: 'Price at resistance, call wall covering — the ceiling may be dissolving.',
                order: 2, terminal: false, activation: 'active', surfaceAs: 'at_resistance', tags: ['covering'],
                primitiveKeys: ['spotPos', 'callWallIntent'], thresholdKeys: ['zone_res'],
                condition: fn (PrimitiveSet $p, array $t): bool => $p->spotPos !== null && $p->spotPos >= $t['zone_res']
                    && $p->callWallIntent === 'covering',
                reason: fn (PrimitiveSet $p, array $t): string => sprintf(
                    'spotPos %.2f ≥ zone_res %.2f and call wall covering (ΔOI %s)',
                    $p->spotPos, $t['zone_res'], $p->callWallDeltaOiRel !== null ? sprintf('%.2f', $p->callWallDeltaOiRel) : 'n/a',
                ),
            ),
            new ArchetypeDefinition(
                id: 'shelf_breaking', label: 'Shelf breaking', gloss: 'Price at support, put wall covering — the floor may be giving way.',
                order: 3, terminal: false, activation: 'active', surfaceAs: 'at_support', tags: ['covering'],
                primitiveKeys: ['spotPos', 'putWallIntent'], thresholdKeys: ['zone_sup'],
                condition: fn (PrimitiveSet $p, array $t): bool => $p->spotPos !== null && $p->spotPos <= $t['zone_sup']
                    && $p->putWallIntent === 'covering',
                reason: fn (PrimitiveSet $p, array $t): string => sprintf(
                    'spotPos %.2f ≤ zone_sup %.2f and put wall covering (ΔOI %s)',
                    $p->spotPos, $t['zone_sup'], $p->putWallDeltaOiRel !== null ? sprintf('%.2f', $p->putWallDeltaOiRel) : 'n/a',
                ),
            ),
            new ArchetypeDefinition(
                id: 'resistance_roof', label: 'Resistance roof', gloss: 'Price at resistance, call wall defending sharply — capped here.',
                order: 4, terminal: false, activation: 'active', surfaceAs: 'at_resistance', tags: ['defending'],
                primitiveKeys: ['spotPos', 'callWallIntent', 'concentrationCall'], thresholdKeys: ['zone_res', 'concentration_floor'],
                condition: fn (PrimitiveSet $p, array $t): bool => $p->spotPos !== null && $p->spotPos >= $t['zone_res']
                    && $p->callWallIntent === 'defending'
                    && $p->concentrationCall !== null && $p->concentrationCall >= $t['concentration_floor'],
                reason: fn (PrimitiveSet $p, array $t): string => sprintf(
                    'spotPos %.2f ≥ zone_res %.2f, call wall defending, concentration %.2f ≥ %.2f',
                    $p->spotPos, $t['zone_res'], $p->concentrationCall, $t['concentration_floor'],
                ),
            ),
            new ArchetypeDefinition(
                id: 'support_shelf', label: 'Support shelf', gloss: 'Price at support, put wall defending sharply — floored here.',
                order: 5, terminal: false, activation: 'active', surfaceAs: 'at_support', tags: ['defending'],
                primitiveKeys: ['spotPos', 'putWallIntent', 'concentrationPut'], thresholdKeys: ['zone_sup', 'concentration_floor'],
                condition: fn (PrimitiveSet $p, array $t): bool => $p->spotPos !== null && $p->spotPos <= $t['zone_sup']
                    && $p->putWallIntent === 'defending'
                    && $p->concentrationPut !== null && $p->concentrationPut >= $t['concentration_floor'],
                reason: fn (PrimitiveSet $p, array $t): string => sprintf(
                    'spotPos %.2f ≤ zone_sup %.2f, put wall defending, concentration %.2f ≥ %.2f',
                    $p->spotPos, $t['zone_sup'], $p->concentrationPut, $t['concentration_floor'],
                ),
            ),
            new ArchetypeDefinition(
                id: 'compression', label: 'Compression', gloss: 'Both walls present, gap narrowing, spot mid-channel — range tightening.',
                order: 6, terminal: false, activation: 'shadow', surfaceAs: 'compression', tags: [],
                primitiveKeys: ['callWall', 'putWall', 'spotPos', 'gapTrendIntraday'], thresholdKeys: ['mid_low', 'mid_high'],
                // Phase-1 uses the intraday gap-narrowing proxy; the true multi-session
                // gap-percentile `compressed` replaces it once ≥20 sessions exist (PL-v2 §5).
                condition: fn (PrimitiveSet $p, array $t): bool => $p->callWall !== null && $p->putWall !== null
                    && $p->spotPos !== null && $p->spotPos >= $t['mid_low'] && $p->spotPos <= $t['mid_high']
                    && $p->gapTrendIntraday === 'narrow',
                reason: fn (PrimitiveSet $p, array $t): string => sprintf(
                    'both walls present, spotPos %.2f in [%.2f, %.2f] mid-channel, gap narrowing intraday',
                    $p->spotPos, $t['mid_low'], $t['mid_high'],
                ),
            ),
            new ArchetypeDefinition(
                id: 'expansion', label: 'Expansion', gloss: 'Both walls migrating one direction, gap stable/wide — directional drift.',
                order: 7, terminal: false, activation: 'shadow', surfaceAs: null, tags: [],
                // Requires multi-session wall migration (not computable in Phase 1) → never
                // matches yet; registered + shadow so it promotes by config once history exists.
                primitiveKeys: [], thresholdKeys: [],
                condition: fn (PrimitiveSet $p, array $t): bool => false,
                reason: fn (PrimitiveSet $p, array $t): string => 'expansion needs multi-session wall migration (unavailable in Phase 1)',
            ),
            new ArchetypeDefinition(
                id: 'diffuse', label: 'Diffuse', gloss: 'No concentrated walls — OI smeared. Honest "no structure" state.',
                order: 8, terminal: true, activation: 'active', surfaceAs: 'diffuse', tags: [],
                primitiveKeys: [], thresholdKeys: [],
                condition: fn (PrimitiveSet $p, array $t): bool => true,
                reason: fn (PrimitiveSet $p, array $t): string => 'no cascade rule matched — walls/zone/compression conditions unmet (honest null)',
            ),
        ];

        usort($defs, fn (ArchetypeDefinition $a, ArchetypeDefinition $b) => $a->order <=> $b->order);

        return $defs;
    }
}
