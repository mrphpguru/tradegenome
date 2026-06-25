<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\PrimitiveSet;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Builds the Primitive Layer v2 set (§1–6 of docs/MK-1_PRIMITIVE_LAYER_V2.md) from a single
 * immutable OptionChainCapture plus that day's frozen-open baseline. Pure and deterministic:
 * the same (capture, baseline, versions) always yields the same PrimitiveSet, so structure is
 * re-derivable and backfillable. Honours the analytics read-only invariant — no writes.
 *
 * Universal contract: a primitive that cannot be computed is null with a reason code, never a
 * fabricated value and never a throw. Null walls propagate to null clarity/spotPos/gap, which
 * the classifier reads as an honest `diffuse`, never a wrong archetype.
 */
final class PrimitiveBuilder
{
    /** Relative tolerance for calling the intraday gap flat rather than narrowing/widening. */
    private const GAP_TREND_EPS = 0.02;

    public function __construct(private readonly BandResolver $bands) {}

    public function build(OptionChainCapture $capture, ?OptionChainDailyBaseline $baseline = null): PrimitiveSet
    {
        $primitivesVersion = (string) config('marketdata.primitives.primitives_version');
        $bandConfigVersion = (string) config('marketdata.primitives.band_config.version');
        $params = $this->resolveParams($capture->underlying);

        $reasons = [];
        // gapPercentile / wall-migration are multi-session — registered but null in Phase 1.
        $reasons['gap_percentile'] = 'insufficient_history';

        $rows = $this->rows($capture->strikes);
        $spot = (float) $capture->future_ref;
        $capturedAt = CarbonImmutable::parse($capture->captured_at);
        $baselinePresent = $baseline !== null;

        $dte = $this->dte($capturedAt, $capture->expiry_date);
        $maxPain = ChainMath::maxPain($rows);
        $maxPainDistance = $maxPain !== null && $spot > 0.0 ? abs($spot - $maxPain) : null;
        $pcr = ChainMath::pcr(array_sum(array_column($rows, 'pe')), array_sum(array_column($rows, 'ce')));

        if ($spot <= 0.0 || $rows === []) {
            $reasons['spot'] = $spot <= 0.0 ? 'missing_spot' : 'no_strikes';

            return $this->degraded($capture, $capturedAt, $spot, $baselinePresent, $primitivesVersion, $bandConfigVersion, $reasons);
        }

        $band = $this->bands->resolve(array_column($rows, 'strike'), $spot, $params);
        $walls = $this->walls($rows, $spot, $band['low'], $band['high']);

        // §3 band-relative concentration, directional (call-side vs put-side band populations).
        $callBand = array_filter($rows, fn ($r) => $r['strike'] >= $spot && $r['strike'] <= $band['high']);
        $putBand = array_filter($rows, fn ($r) => $r['strike'] <= $spot && $r['strike'] >= $band['low']);
        $concentrationCall = $this->concentration(array_column($callBand, 'ce'));
        $concentrationPut = $this->concentration(array_column($putBand, 'pe'));
        $clarity = $this->maxNullable($concentrationCall, $concentrationPut);
        if ($clarity === null) {
            $reasons['clarity'] = 'band_oi_zero';
        }

        // §5 gap + §4 spot position.
        $gap = $walls['callWall'] !== null && $walls['putWall'] !== null
            ? $walls['callWall'] - $walls['putWall']
            : null;
        $gapMoneyness = $gap !== null ? $gap / $spot : null;

        $spotPos = null;
        $spotOutOfBand = false;
        if ($gap !== null && $gap > 0.0) {
            $raw = ($spot - $walls['putWall']) / $gap;
            $spotOutOfBand = $raw < 0.0 || $raw > 1.0;
            $spotPos = max(-0.25, min(1.25, $raw));
        } else {
            $reasons['spot_pos'] = $gap === null ? 'no_wall' : 'gap_zero';
        }

        // §5 intraday gap trend + §6 defend/cover, both vs the frozen open.
        $gapTrend = null;
        $callIntent = null;
        $callDelta = null;
        $putIntent = null;
        $putDelta = null;

        if ($baseline !== null) {
            $openRows = $this->rows($baseline->capture?->strikes ?? collect());
            $openSpot = (float) ($baseline->opening_spot ?? 0.0);

            if ($openRows !== [] && $openSpot > 0.0) {
                $openBand = $this->bands->resolve(array_column($openRows, 'strike'), $openSpot, $params);
                $openWalls = $this->walls($openRows, $openSpot, $openBand['low'], $openBand['high']);
                $openGap = $openWalls['callWall'] !== null && $openWalls['putWall'] !== null
                    ? $openWalls['callWall'] - $openWalls['putWall']
                    : null;

                $gapTrend = $this->gapTrend($gap, $openGap);
                if ($gapTrend === null) {
                    $reasons['gap_trend'] = 'open_gap_unavailable';
                }

                [$callIntent, $callDelta] = $this->intent($walls['callWall'], $walls['callOi'], $openRows, 'ce', $params);
                [$putIntent, $putDelta] = $this->intent($walls['putWall'], $walls['putOi'], $openRows, 'pe', $params);
            } else {
                $reasons['intent'] = 'baseline_chain_missing';
            }
        } else {
            $reasons['intent'] = 'no_baseline';
        }

        return new PrimitiveSet(
            underlying: $capture->underlying,
            captureId: (int) $capture->id,
            capturedAt: $capturedAt,
            spot: $spot,
            callWall: $walls['callWall'],
            callWallOi: $walls['callOi'],
            putWall: $walls['putWall'],
            putWallOi: $walls['putOi'],
            bandLow: $band['low'],
            bandHigh: $band['high'],
            bandCallStrikes: $band['callStrikes'],
            bandPutStrikes: $band['putStrikes'],
            bandReason: $band['reason'],
            concentrationCall: $concentrationCall,
            concentrationPut: $concentrationPut,
            clarity: $clarity,
            spotPos: $spotPos,
            spotOutOfBand: $spotOutOfBand,
            gap: $gap,
            gapMoneyness: $gapMoneyness,
            gapTrendIntraday: $gapTrend,
            callWallIntent: $callIntent,
            callWallDeltaOiRel: $callDelta,
            putWallIntent: $putIntent,
            putWallDeltaOiRel: $putDelta,
            baselinePresent: $baselinePresent,
            dte: $dte,
            maxPain: $maxPain,
            maxPainDistance: $maxPainDistance,
            pcr: $pcr,
            primitivesVersion: $primitivesVersion,
            bandConfigVersion: $bandConfigVersion,
            reasons: $reasons,
        );
    }

    /** @return array{m: float, m_max: float, min_side: int, theta_defend: float, theta_cover: float, min_open_oi: int} */
    private function resolveParams(string $underlying): array
    {
        $config = config('marketdata.primitives.band_config');
        $symbol = strtoupper(str_replace(' ', '', trim($underlying)));

        return array_merge($config['default'], $config['symbols'][$symbol] ?? []);
    }

    /**
     * @param  Collection<int, \App\Domain\MarketData\Models\OptionChainStrike>  $strikes
     * @return list<array{strike: float, ce: int, pe: int}>
     */
    private function rows(Collection $strikes): array
    {
        return $strikes
            ->map(fn ($s) => ['strike' => (float) $s->strike, 'ce' => (int) $s->ce_oi, 'pe' => (int) $s->pe_oi])
            ->values()
            ->all();
    }

    /**
     * §1–2 directional, band-relative walls. callWall = max CE-OI strike at/above spot within
     * band; putWall = max PE-OI strike at/below spot within band. Ties → nearest spot.
     *
     * @param  list<array{strike: float, ce: int, pe: int}>  $rows
     * @return array{callWall: ?float, callOi: ?int, putWall: ?float, putOi: ?int}
     */
    private function walls(array $rows, float $spot, float $low, float $high): array
    {
        $callWall = $callOi = $putWall = $putOi = null;
        $callBestOi = $callBestDist = $putBestOi = $putBestDist = null;

        foreach ($rows as $r) {
            if ($r['strike'] >= $spot && $r['strike'] <= $high && $r['ce'] > 0) {
                $dist = $r['strike'] - $spot;
                if ($callBestOi === null || $r['ce'] > $callBestOi || ($r['ce'] === $callBestOi && $dist < $callBestDist)) {
                    $callBestOi = $r['ce'];
                    $callBestDist = $dist;
                    $callWall = $r['strike'];
                    $callOi = $r['ce'];
                }
            }
            if ($r['strike'] <= $spot && $r['strike'] >= $low && $r['pe'] > 0) {
                $dist = $spot - $r['strike'];
                if ($putBestOi === null || $r['pe'] > $putBestOi || ($r['pe'] === $putBestOi && $dist < $putBestDist)) {
                    $putBestOi = $r['pe'];
                    $putBestDist = $dist;
                    $putWall = $r['strike'];
                    $putOi = $r['pe'];
                }
            }
        }

        return ['callWall' => $callWall, 'callOi' => $callOi, 'putWall' => $putWall, 'putOi' => $putOi];
    }

    /**
     * §3 concentration = top-2 OI / total OI over a band-side population.
     *
     * @param  list<int>  $oi
     */
    private function concentration(array $oi): ?float
    {
        $total = array_sum($oi);
        if ($total <= 0) {
            return null;
        }

        rsort($oi);
        $top2 = ($oi[0] ?? 0) + ($oi[1] ?? 0);

        return round($top2 / $total, 4);
    }

    /**
     * §6 defending vs covering at a wall, vs the same strike's frozen-open OI.
     *
     * @param  list<array{strike: float, ce: int, pe: int}>  $openRows
     * @param  'ce'|'pe'  $side
     * @param  array{theta_defend: float, theta_cover: float, min_open_oi: int}  $params
     * @return array{0: ?string, 1: ?float}  [intent, relativeDelta]
     */
    private function intent(?float $wall, ?int $nowOi, array $openRows, string $side, array $params): array
    {
        if ($wall === null || $nowOi === null) {
            return [null, null];
        }

        $openOi = 0;
        foreach ($openRows as $r) {
            if ($r['strike'] === $wall) {
                $openOi = $r[$side];
                break;
            }
        }

        if ($openOi < max(1, $params['min_open_oi'])) {
            return ['neutral', null]; // illiquid open would inflate the ratio — suppress it
        }

        $rel = round(($nowOi - $openOi) / $openOi, 4);
        $intent = match (true) {
            $rel > $params['theta_defend'] => 'defending',
            $rel < -$params['theta_cover'] => 'covering',
            default => 'neutral',
        };

        return [$intent, $rel];
    }

    /** Days to expiry of the active series, floored at 0; null when expiry is unknown. */
    private function dte(CarbonImmutable $capturedAt, $expiryDate): ?int
    {
        if ($expiryDate === null) {
            return null;
        }

        return max(0, (int) $capturedAt->startOfDay()->diffInDays(CarbonImmutable::parse($expiryDate)->startOfDay(), false));
    }

    private function gapTrend(?float $gap, ?float $openGap): ?string
    {
        if ($gap === null || $openGap === null || $openGap <= 0.0) {
            return null;
        }

        $ratio = $gap / $openGap;

        return match (true) {
            $ratio < 1.0 - self::GAP_TREND_EPS => 'narrow',
            $ratio > 1.0 + self::GAP_TREND_EPS => 'widen',
            default => 'flat',
        };
    }

    private function maxNullable(?float $a, ?float $b): ?float
    {
        return match (true) {
            $a === null => $b,
            $b === null => $a,
            default => max($a, $b),
        };
    }

    private function degraded(
        OptionChainCapture $capture,
        CarbonImmutable $capturedAt,
        float $spot,
        bool $baselinePresent,
        string $primitivesVersion,
        string $bandConfigVersion,
        array $reasons,
    ): PrimitiveSet {
        return new PrimitiveSet(
            underlying: $capture->underlying,
            captureId: (int) $capture->id,
            capturedAt: $capturedAt,
            spot: $spot,
            callWall: null, callWallOi: null, putWall: null, putWallOi: null,
            bandLow: 0.0, bandHigh: 0.0, bandCallStrikes: 0, bandPutStrikes: 0, bandReason: 'target',
            concentrationCall: null, concentrationPut: null, clarity: null,
            spotPos: null, spotOutOfBand: false,
            gap: null, gapMoneyness: null, gapTrendIntraday: null,
            callWallIntent: null, callWallDeltaOiRel: null, putWallIntent: null, putWallDeltaOiRel: null,
            baselinePresent: $baselinePresent,
            dte: $this->dte($capturedAt, $capture->expiry_date),
            maxPain: null, maxPainDistance: null, pcr: null,
            primitivesVersion: $primitivesVersion,
            bandConfigVersion: $bandConfigVersion,
            reasons: $reasons,
        );
    }
}
