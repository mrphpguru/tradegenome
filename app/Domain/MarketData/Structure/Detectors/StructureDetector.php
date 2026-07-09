<?php

namespace App\Domain\MarketData\Structure\Detectors;

use App\Domain\MarketData\Structure\DTOs\Fact;
use App\Domain\MarketData\Structure\DTOs\PriceRef;
use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Enums\FactType;

/**
 * Layer 2 of the classic candle-SMC Structure engine (docs/smc-engine-clasic/10). Consumes the
 * External swing facts (Layer 1) plus bar closes and emits Break-of-Structure (BOS) and
 * Change-of-Character (CHoCH) facts. It re-derives nothing from raw pivots — it reads swing facts.
 *
 * Rule (MVP, close-through on External swings): walking bars causally, the last External swing high
 * is the active reference high (mirror for lows). When a bar CLOSES beyond a reference, that is a
 * break — a BOS if it continues the prevailing trend (or from neutral), a CHoCH if it is the first
 * break against it. Trend is tracked internally to classify, and is separately a projection over
 * these facts (TrendProjection). The break is knowable at the breaking bar's close, so
 * formed_at = confirmed_at = that bar (no look-ahead).
 */
final class StructureDetector
{
    /**
     * @param  Fact[]  $swingFacts  Layer-1 swing facts (internal + external; only External are used)
     * @param  iterable<array-key,mixed>  $bars  ordered oldest→newest; each exposes `close` (+ `ts`)
     * @return Fact[]  BOS/CHoCH facts in confirmation order
     */
    public function detect(array $swingFacts, iterable $bars, string $symbol, string $timeframe, ?string $derivationRunId = null): array
    {
        $cfg = config('structure.detectors.structure') ?? ['version' => '1', 'params_version' => '1'];
        $detectorVersion = (string) $cfg['version'];
        $paramsVersion = (string) $cfg['params_version'];
        $schemaVersion = (string) config('structure.schema_version');

        // External swing highs/lows, indexed by the bar they confirm on.
        $confirmHigh = [];
        $confirmLow = [];
        foreach ($this->externalSwings($swingFacts) as $s) {
            if ($s['high']) {
                $confirmHigh[$s['confirmed']][] = $s;
            } else {
                $confirmLow[$s['confirmed']][] = $s;
            }
        }

        $closes = [];
        $tss = [];
        foreach ($bars as $bar) {
            $closes[] = (float) data_get($bar, 'close');
            $tss[] = data_get($bar, 'ts') !== null ? (string) data_get($bar, 'ts') : null;
        }

        $refHigh = null;   // ['price'=>, 'factId'=>] or null
        $refLow = null;
        $trend = 'neutral';
        $facts = [];

        for ($i = 0, $n = count($closes); $i < $n; $i++) {
            foreach ($confirmHigh[$i] ?? [] as $s) {
                $refHigh = ['price' => $s['price'], 'factId' => $s['factId']];
            }
            foreach ($confirmLow[$i] ?? [] as $s) {
                $refLow = ['price' => $s['price'], 'factId' => $s['factId']];
            }

            $close = $closes[$i];
            if ($refHigh !== null && $close > $refHigh['price']) {
                $facts[] = $this->break($i, $tss[$i], Direction::Bullish, $trend === 'down', $refHigh, $symbol, $timeframe, $detectorVersion, $paramsVersion, $schemaVersion, $derivationRunId);
                $trend = 'up';
                $refHigh = null;
            } elseif ($refLow !== null && $close < $refLow['price']) {
                $facts[] = $this->break($i, $tss[$i], Direction::Bearish, $trend === 'up', $refLow, $symbol, $timeframe, $detectorVersion, $paramsVersion, $schemaVersion, $derivationRunId);
                $trend = 'down';
                $refLow = null;
            }
        }

        return $facts;
    }

    /**
     * @param  array{price:float,factId:string}  $ref
     */
    private function break(int $i, ?string $ts, Direction $dir, bool $againstTrend, array $ref, string $symbol, string $tf, string $dv, string $pv, string $sv, ?string $runId): Fact
    {
        $type = $againstTrend ? FactType::StructureChoch : FactType::StructureBos;
        $priceRef = PriceRef::level($ref['price']);
        $factId = \App\Domain\MarketData\Structure\Identity\FactId::for($type, $symbol, $tf, $i, $dir, $priceRef, $dv, $pv);

        return new Fact(
            factId: $factId,
            factType: $type,
            symbol: $symbol,
            timeframe: $tf,
            formedAtIndex: $i,
            formedAtTs: $ts,
            confirmedAtIndex: $i,
            confirmedAtTs: $ts,
            direction: $dir,
            priceRef: $priceRef,
            attributes: ['broken_level' => $ref['price']],
            detector: 'structure',
            detectorVersion: $dv,
            paramsVersion: $pv,
            schemaVersion: $sv,
            derivedFrom: [$ref['factId']],
            derivationRunId: $runId,
        );
    }

    /**
     * @param  Fact[]  $swingFacts
     * @return list<array{high:bool,price:float,formed:int,confirmed:int,factId:string}>  confirmation-ordered
     */
    private function externalSwings(array $swingFacts): array
    {
        $out = [];
        foreach ($swingFacts as $f) {
            if (($f->attributes['scope'] ?? null) !== 'external') {
                continue;
            }
            if ($f->factType !== FactType::SwingHigh && $f->factType !== FactType::SwingLow) {
                continue;
            }
            $out[] = [
                'high' => $f->factType === FactType::SwingHigh,
                'price' => (float) $f->priceRef->values['price'],
                'formed' => $f->formedAtIndex,
                'confirmed' => $f->confirmedAtIndex,
                'factId' => $f->factId,
            ];
        }
        usort($out, fn ($a, $b) => [$a['confirmed'], $a['formed']] <=> [$b['confirmed'], $b['formed']]);

        return $out;
    }
}
