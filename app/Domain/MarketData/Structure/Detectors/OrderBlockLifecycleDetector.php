<?php

namespace App\Domain\MarketData\Structure\Detectors;

use App\Domain\MarketData\Structure\DTOs\Fact;
use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Enums\FactType;
use App\Domain\MarketData\Structure\Identity\FactId;

/**
 * Layer 5 lifecycle detector (docs/smc-engine-clasic/13, 05). Emits, for each order block, the
 * immutable transitions of its life without ever mutating the block:
 *  - `orderflow.mitigation`  — the first bar after confirmation whose range re-enters the OB zone.
 *  - `orderflow.invalidation` — the first bar that CLOSES beyond the far side of the zone (the block
 *    failed): bullish OB closes below its bottom, bearish OB closes above its top.
 * State (`live`/`mitigated`/`invalidated`) is a projection over these facts (StateResolver).
 */
final class OrderBlockLifecycleDetector
{
    /**
     * @param  Fact[]  $orderBlocks
     * @param  iterable<array-key,mixed>  $bars  each exposes high/low/close (+ ts)
     * @return Fact[]
     */
    public function detect(array $orderBlocks, iterable $bars, string $symbol, string $timeframe, ?string $derivationRunId = null): array
    {
        $cfg = config('structure.detectors.order_block');
        $dv = (string) $cfg['version'];
        $pv = (string) $cfg['params_version'];
        $sv = (string) config('structure.schema_version');

        $rows = [];
        foreach ($bars as $bar) {
            $rows[] = [
                'high' => (float) data_get($bar, 'high'),
                'low' => (float) data_get($bar, 'low'),
                'close' => (float) data_get($bar, 'close'),
                'ts' => data_get($bar, 'ts') !== null ? (string) data_get($bar, 'ts') : null,
            ];
        }
        $n = count($rows);

        $facts = [];
        foreach ($orderBlocks as $ob) {
            if ($ob->factType !== FactType::OrderflowOrderBlock) {
                continue;
            }
            $top = (float) $ob->priceRef->values['top'];
            $bottom = (float) $ob->priceRef->values['bottom'];
            $bullish = $ob->direction === Direction::Bullish;
            $mitigated = false;

            for ($i = $ob->confirmedAtIndex + 1; $i < $n; $i++) {
                $r = $rows[$i];

                if (! $mitigated && $r['low'] <= $top && $r['high'] >= $bottom) {
                    $facts[] = $this->lifecycle(FactType::OrderflowMitigation, 'order_block_mitigation', $ob, $i, $r['ts'], $symbol, $timeframe, $dv, $pv, $sv, $derivationRunId);
                    $mitigated = true;
                }

                $invalidated = $bullish ? $r['close'] < $bottom : $r['close'] > $top;
                if ($invalidated) {
                    $facts[] = $this->lifecycle(FactType::OrderflowInvalidation, 'order_block_invalidation', $ob, $i, $r['ts'], $symbol, $timeframe, $dv, $pv, $sv, $derivationRunId);
                    break; // an invalidated block is done
                }
            }
        }

        return $facts;
    }

    private function lifecycle(FactType $type, string $detector, Fact $ob, int $i, ?string $ts, string $symbol, string $tf, string $dv, string $pv, string $sv, ?string $runId): Fact
    {
        $priceRef = $ob->priceRef; // reference the OB zone
        $factId = FactId::for($type, $symbol, $tf, $i, $ob->direction, $priceRef, $dv, $pv, $ob->factId);

        return new Fact(
            factId: $factId,
            factType: $type,
            symbol: $symbol,
            timeframe: $tf,
            formedAtIndex: $i,
            formedAtTs: $ts,
            confirmedAtIndex: $i,
            confirmedAtTs: $ts,
            direction: $ob->direction,
            priceRef: $priceRef,
            attributes: [],
            detector: $detector,
            detectorVersion: $dv,
            paramsVersion: $pv,
            schemaVersion: $sv,
            derivedFrom: [$ob->factId],
            lifecycleOf: $ob->factId,
            derivationRunId: $runId,
        );
    }
}
