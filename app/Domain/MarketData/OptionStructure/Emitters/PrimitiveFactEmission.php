<?php

namespace App\Domain\MarketData\OptionStructure\Emitters;

use App\Domain\MarketData\OptionStructure\Enums\OptionFactType;
use App\Domain\MarketData\OptionStructure\Facts\OptionFact;
use App\Domain\MarketData\OptionStructure\Facts\OptionFactId;
use App\Domain\MarketData\OptionStructure\Facts\PrimitiveSnapshot;

/**
 * Fact emitters (docs/option-structure-engine/02) — one packaging responsibility per fact type. Each
 * `emit*` method is a pure adapter: it reads the frozen Primitive Snapshot and packages a value into an
 * `option.*` fact envelope. **No mathematics** (Rule 19) — PrimitiveBuilder is the sole owner of every
 * calculation; these methods only wrap/version/emit. Values are copied byte-for-byte (never rounded or
 * converted), so the emitted facts reconstruct the snapshot exactly (Snapshot Parity Test).
 *
 * A primary value that is null yields NO fact (honest absence, null-over-fabrication). Band and
 * spot-position are always present (always-computed primitives) and always emitted.
 */
final class PrimitiveFactEmission
{
    /** @return OptionFact[] */
    public function emit(PrimitiveSnapshot $snap, EmitContext $ctx): array
    {
        $v = $snap->toArray();

        return array_values(array_filter([
            $this->emitCallWall($v, $ctx),
            $this->emitPutWall($v, $ctx),
            $this->emitBand($v, $ctx),
            $this->emitConcentration($v, $ctx),
            $this->emitSpotPosition($v, $ctx),
            $this->emitGap($v, $ctx),
            $this->emitMaxPain($v, $ctx),
            $this->emitPcr($v, $ctx),
            $this->emitDte($v, $ctx),
        ]));
    }

    private function emitCallWall(array $v, EmitContext $ctx): ?OptionFact
    {
        return $v['call_wall'] === null ? null : $this->fact(OptionFactType::CallWall, $this->level($v['call_wall']),
            ['oi' => $v['call_wall_oi'], 'intent' => $v['call_wall_intent'], 'delta_oi_rel' => $v['call_wall_delta_oi_rel']], $ctx);
    }

    private function emitPutWall(array $v, EmitContext $ctx): ?OptionFact
    {
        return $v['put_wall'] === null ? null : $this->fact(OptionFactType::PutWall, $this->level($v['put_wall']),
            ['oi' => $v['put_wall_oi'], 'intent' => $v['put_wall_intent'], 'delta_oi_rel' => $v['put_wall_delta_oi_rel']], $ctx);
    }

    private function emitBand(array $v, EmitContext $ctx): OptionFact
    {
        return $this->fact(OptionFactType::Band, ['shape' => 'zone', 'values' => ['top' => $v['band_high'], 'bottom' => $v['band_low']]],
            ['call_strikes' => $v['band_call_strikes'], 'put_strikes' => $v['band_put_strikes'], 'reason' => $v['band_reason']], $ctx);
    }

    private function emitConcentration(array $v, EmitContext $ctx): ?OptionFact
    {
        $present = $v['concentration_call'] !== null || $v['concentration_put'] !== null || $v['clarity'] !== null;

        return $present ? $this->fact(OptionFactType::Concentration, null,
            ['call' => $v['concentration_call'], 'put' => $v['concentration_put'], 'clarity' => $v['clarity']], $ctx) : null;
    }

    private function emitSpotPosition(array $v, EmitContext $ctx): OptionFact
    {
        return $this->fact(OptionFactType::SpotPosition, $this->level($v['spot']),
            ['spot_pos' => $v['spot_pos'], 'out_of_band' => $v['spot_out_of_band']], $ctx);
    }

    private function emitGap(array $v, EmitContext $ctx): ?OptionFact
    {
        return $v['gap'] === null ? null : $this->fact(OptionFactType::Gap, null,
            ['gap' => $v['gap'], 'moneyness' => $v['gap_moneyness'], 'trend' => $v['gap_trend']], $ctx);
    }

    private function emitMaxPain(array $v, EmitContext $ctx): ?OptionFact
    {
        return $v['max_pain'] === null ? null : $this->fact(OptionFactType::MaxPain, $this->level($v['max_pain']),
            ['distance' => $v['max_pain_distance']], $ctx);
    }

    private function emitPcr(array $v, EmitContext $ctx): ?OptionFact
    {
        return $v['pcr'] === null ? null : $this->fact(OptionFactType::Pcr, null, ['pcr' => $v['pcr']], $ctx);
    }

    private function emitDte(array $v, EmitContext $ctx): ?OptionFact
    {
        return $v['dte'] === null ? null : $this->fact(OptionFactType::Dte, null, ['dte' => $v['dte']], $ctx);
    }

    private function level(float|int $price): array
    {
        return ['shape' => 'level', 'values' => ['price' => $price]];
    }

    private function fact(OptionFactType $type, ?array $priceRef, array $attributes, EmitContext $ctx): OptionFact
    {
        $factId = OptionFactId::for($type, $ctx->underlying, $ctx->series, $ctx->cadence, $ctx->formedAtIndex, $priceRef, $ctx->primitivesVersion, $ctx->bandConfigVersion);

        return new OptionFact(
            factId: $factId, factType: $type,
            underlying: $ctx->underlying, series: $ctx->series, cadence: $ctx->cadence,
            formedAtIndex: $ctx->formedAtIndex, formedAtTs: $ctx->formedAtTs,
            confirmedAtIndex: $ctx->formedAtIndex, confirmedAtTs: $ctx->formedAtTs,
            priceRef: $priceRef, attributes: $attributes,
            primitivesVersion: $ctx->primitivesVersion, bandConfigVersion: $ctx->bandConfigVersion,
            schemaVersion: $ctx->schemaVersion, derivationRunId: $ctx->derivationRunId,
        );
    }
}
