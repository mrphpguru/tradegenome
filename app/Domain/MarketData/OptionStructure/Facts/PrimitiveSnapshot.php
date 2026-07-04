<?php

namespace App\Domain\MarketData\OptionStructure\Facts;

use App\Domain\MarketData\DTOs\PrimitiveSet;

/**
 * The Primitive Snapshot (docs/option-structure-engine/02) — an immutable, frozen representation of
 * everything PrimitiveBuilder already computed. It performs NO mathematics (Rule 19): it copies the
 * PrimitiveSet's values, and can also be reconstructed from the emitted `option.*` facts. The Snapshot
 * Parity Test asserts the two reconstructions are identical, so a divergence between PrimitiveBuilder
 * and the emitters is caught immediately.
 */
final readonly class PrimitiveSnapshot
{
    /** @param array<string,mixed> $values the canonical primitive value map */
    private function __construct(public array $values) {}

    /** Copy the PrimitiveSet's outputs verbatim — no computation, no rounding, no conversion. */
    public static function fromPrimitiveSet(PrimitiveSet $p): self
    {
        return new self([
            'call_wall' => $p->callWall, 'call_wall_oi' => $p->callWallOi,
            'call_wall_intent' => $p->callWallIntent, 'call_wall_delta_oi_rel' => $p->callWallDeltaOiRel,
            'put_wall' => $p->putWall, 'put_wall_oi' => $p->putWallOi,
            'put_wall_intent' => $p->putWallIntent, 'put_wall_delta_oi_rel' => $p->putWallDeltaOiRel,
            'band_low' => $p->bandLow, 'band_high' => $p->bandHigh,
            'band_call_strikes' => $p->bandCallStrikes, 'band_put_strikes' => $p->bandPutStrikes,
            'band_reason' => $p->bandReason,
            'concentration_call' => $p->concentrationCall, 'concentration_put' => $p->concentrationPut,
            'clarity' => $p->clarity,
            'spot' => $p->spot, 'spot_pos' => $p->spotPos, 'spot_out_of_band' => $p->spotOutOfBand,
            'gap' => $p->gap, 'gap_moneyness' => $p->gapMoneyness, 'gap_trend' => $p->gapTrendIntraday,
            'max_pain' => $p->maxPain, 'max_pain_distance' => $p->maxPainDistance,
            'pcr' => $p->pcr, 'dte' => $p->dte,
        ]);
    }

    /**
     * Reconstruct the snapshot from the emitted facts. Absent facts leave their fields null (honest
     * absence). Keyed by fact_type value; each item exposes `price_ref` + `attributes` as arrays.
     *
     * @param  array<string,array{price_ref:?array,attributes:?array}>  $byType
     */
    public static function fromFacts(array $byType): self
    {
        $lvl = fn (?array $f) => $f['price_ref']['values']['price'] ?? null;
        $attr = fn (?array $f, string $k) => $f['attributes'][$k] ?? null;

        $cw = $byType['option.call_wall'] ?? null;
        $pw = $byType['option.put_wall'] ?? null;
        $band = $byType['option.band'] ?? null;
        $con = $byType['option.concentration'] ?? null;
        $sp = $byType['option.spot_position'] ?? null;
        $gap = $byType['option.gap'] ?? null;
        $mp = $byType['option.max_pain'] ?? null;
        $pcr = $byType['option.pcr'] ?? null;
        $dte = $byType['option.dte'] ?? null;

        return new self([
            'call_wall' => $lvl($cw), 'call_wall_oi' => $attr($cw, 'oi'),
            'call_wall_intent' => $attr($cw, 'intent'), 'call_wall_delta_oi_rel' => $attr($cw, 'delta_oi_rel'),
            'put_wall' => $lvl($pw), 'put_wall_oi' => $attr($pw, 'oi'),
            'put_wall_intent' => $attr($pw, 'intent'), 'put_wall_delta_oi_rel' => $attr($pw, 'delta_oi_rel'),
            'band_low' => $band['price_ref']['values']['bottom'] ?? null,
            'band_high' => $band['price_ref']['values']['top'] ?? null,
            'band_call_strikes' => $attr($band, 'call_strikes'), 'band_put_strikes' => $attr($band, 'put_strikes'),
            'band_reason' => $attr($band, 'reason'),
            'concentration_call' => $attr($con, 'call'), 'concentration_put' => $attr($con, 'put'),
            'clarity' => $attr($con, 'clarity'),
            'spot' => $lvl($sp), 'spot_pos' => $attr($sp, 'spot_pos'), 'spot_out_of_band' => $attr($sp, 'out_of_band'),
            'gap' => $attr($gap, 'gap'), 'gap_moneyness' => $attr($gap, 'moneyness'), 'gap_trend' => $attr($gap, 'trend'),
            'max_pain' => $lvl($mp), 'max_pain_distance' => $attr($mp, 'distance'),
            'pcr' => $attr($pcr, 'pcr'), 'dte' => $attr($dte, 'dte'),
        ]);
    }

    /**
     * The canonical (JSON) form. The emitted facts are stored as JSON, so parity is asserted in the
     * JSON representation — this normalises only the float-vs-int spelling of whole numbers (a
     * representation artifact of JSON), never a value. A genuine value change (e.g. a rounded primitive)
     * still differs here, so Rule 19 drift is still caught byte-for-byte.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return json_decode(json_encode($this->values, JSON_THROW_ON_ERROR), true);
    }

    public function equals(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }
}
