<?php

namespace App\Domain\MarketData\OptionStructure\Archetype;

use App\Domain\MarketData\DTOs\PrimitiveSet;
use App\Domain\MarketData\OptionStructure\Emitters\EmitContext;
use App\Domain\MarketData\OptionStructure\Enums\OptionFactType;
use App\Domain\MarketData\OptionStructure\Facts\OptionFact;
use App\Domain\MarketData\OptionStructure\Facts\OptionFactId;
use App\Domain\MarketData\OptionStructure\Facts\PrimitiveSnapshot;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;
use App\Domain\MarketData\Services\ArchetypeClassifier;
use Carbon\CarbonImmutable;

/**
 * Layer 3 · Archetype (docs/option-structure-engine/01, 08 §5b). Wraps the existing MK-1
 * ArchetypeClassifier UNCHANGED (Rule 22 · Classifiers Never Invent Facts) and emits exactly one
 * immutable `option.archetype` fact per capture.
 *
 * Rule 20/22: the classifier's input is reconstructed from the immutable Primary Facts (the same values
 * the PrimitiveSet carries, proven by Snapshot Parity) — this class never touches PrimitiveBuilder and
 * never touches a raw OptionChainCapture. It classifies; it does not calculate. No salience (salience
 * is a Lens concern, not the classifier). Complete provenance: derived_from → the Primary Facts read.
 */
final class ArchetypeDetector
{
    public function __construct(private readonly ArchetypeClassifier $classifier) {}

    public function detect(EmitContext $ctx): ?OptionFact
    {
        $rows = OptionStructureFact::query()
            ->where('underlying', strtoupper($ctx->underlying))
            ->when($ctx->series !== null, fn ($q) => $q->where('series', $ctx->series), fn ($q) => $q->whereNull('series'))
            ->where('cadence', $ctx->cadence)
            ->where('formed_at_index', $ctx->formedAtIndex)
            ->where('layer', 1)
            ->get();

        if ($rows->isEmpty()) {
            return null;
        }

        $byType = $rows->keyBy(fn ($f) => $f->fact_type->value)
            ->map(fn ($f) => ['price_ref' => $f->price_ref, 'attributes' => $f->attributes])
            ->all();

        $classification = $this->classifier->classify($this->reconstruct($byType, $ctx));

        return $this->fact($ctx, [
            'archetype_id' => $classification->archetypeId,
            'surface_id' => $classification->surfaceId,
            'surfaced' => $classification->surfaced,
            'matched_order' => $classification->matchedOrder,
            'matched_rule' => $classification->matchedRule,
            'tags' => $classification->tags,
            'classification_reason' => $classification->classificationReason,
            'registry_version' => $classification->registryVersion,
            'thresholds_version' => $classification->thresholdsVersion,
        ], $rows->pluck('fact_id')->all());
    }

    /** Rebuild the classifier's PrimitiveSet input from the Primary Facts (no calculation — Rule 22). */
    private function reconstruct(array $byType, EmitContext $ctx): PrimitiveSet
    {
        $v = PrimitiveSnapshot::fromFacts($byType)->toArray();
        $f = fn ($x) => $x === null ? null : (float) $x;
        $i = fn ($x) => $x === null ? null : (int) $x;

        return new PrimitiveSet(
            underlying: $ctx->underlying,
            captureId: $ctx->formedAtIndex,
            capturedAt: CarbonImmutable::parse($ctx->formedAtTs ?? 'now'),
            spot: (float) ($v['spot'] ?? 0),
            callWall: $f($v['call_wall']), callWallOi: $i($v['call_wall_oi']),
            putWall: $f($v['put_wall']), putWallOi: $i($v['put_wall_oi']),
            bandLow: (float) ($v['band_low'] ?? 0), bandHigh: (float) ($v['band_high'] ?? 0),
            bandCallStrikes: (int) ($v['band_call_strikes'] ?? 0), bandPutStrikes: (int) ($v['band_put_strikes'] ?? 0),
            bandReason: (string) ($v['band_reason'] ?? ''),
            concentrationCall: $f($v['concentration_call']), concentrationPut: $f($v['concentration_put']), clarity: $f($v['clarity']),
            spotPos: $f($v['spot_pos']), spotOutOfBand: (bool) ($v['spot_out_of_band'] ?? false),
            gap: $f($v['gap']), gapMoneyness: $f($v['gap_moneyness']), gapTrendIntraday: $v['gap_trend'],
            callWallIntent: $v['call_wall_intent'], callWallDeltaOiRel: $f($v['call_wall_delta_oi_rel']),
            putWallIntent: $v['put_wall_intent'], putWallDeltaOiRel: $f($v['put_wall_delta_oi_rel']),
            baselinePresent: $v['call_wall_intent'] !== null || $v['put_wall_intent'] !== null,
            dte: $i($v['dte']), maxPain: $f($v['max_pain']), maxPainDistance: $f($v['max_pain_distance']), pcr: $f($v['pcr']),
            primitivesVersion: $ctx->primitivesVersion, bandConfigVersion: $ctx->bandConfigVersion,
        );
    }

    /** @param string[] $derivedFrom */
    private function fact(EmitContext $ctx, array $attributes, array $derivedFrom): OptionFact
    {
        $factId = OptionFactId::for(OptionFactType::Archetype, $ctx->underlying, $ctx->series, $ctx->cadence, $ctx->formedAtIndex, null, $ctx->primitivesVersion, $ctx->bandConfigVersion);

        return new OptionFact(
            factId: $factId, factType: OptionFactType::Archetype,
            underlying: $ctx->underlying, series: $ctx->series, cadence: $ctx->cadence,
            formedAtIndex: $ctx->formedAtIndex, formedAtTs: $ctx->formedAtTs,
            confirmedAtIndex: $ctx->formedAtIndex, confirmedAtTs: $ctx->formedAtTs,
            priceRef: null, attributes: $attributes,
            primitivesVersion: $ctx->primitivesVersion, bandConfigVersion: $ctx->bandConfigVersion, schemaVersion: $ctx->schemaVersion,
            direction: null, derivedFrom: $derivedFrom, derivationRunId: $ctx->derivationRunId,
        );
    }
}
