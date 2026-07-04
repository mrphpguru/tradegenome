<?php

namespace App\Domain\MarketData\Structure\Detectors;

use App\Domain\MarketData\Structure\DTOs\Fact;
use App\Domain\MarketData\Structure\DTOs\PriceRef;
use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Enums\FactType;
use App\Domain\MarketData\Structure\Identity\FactId;

/**
 * Layer 4 lifecycle detector (docs/smc-engine-clasic/12, 05): emits an `imbalance.fill` fact the
 * first time price trades back through an FVG's zone. It does NOT mutate the FVG — it appends a new
 * fact pointing at it (`lifecycle_of`), and the FVG's `live`/`mitigated` state is a projection over
 * these facts. MVP fill rule = full fill (price fully crosses the zone).
 */
final class FvgFillDetector
{
    /**
     * @param  Fact[]  $fvgFacts
     * @param  iterable<array-key,mixed>  $bars
     * @return Fact[]
     */
    public function detect(array $fvgFacts, iterable $bars, string $symbol, string $timeframe, ?string $derivationRunId = null): array
    {
        $cfg = config('structure.detectors.fvg');
        $dv = (string) $cfg['version'];
        $pv = (string) $cfg['params_version'];
        $sv = (string) config('structure.schema_version');

        $rows = [];
        foreach ($bars as $bar) {
            $rows[] = [
                'high' => (float) data_get($bar, 'high'),
                'low' => (float) data_get($bar, 'low'),
                'ts' => data_get($bar, 'ts') !== null ? (string) data_get($bar, 'ts') : null,
            ];
        }
        $n = count($rows);

        $facts = [];
        foreach ($fvgFacts as $fvg) {
            if ($fvg->factType !== FactType::ImbalanceFvg) {
                continue;
            }
            $top = (float) $fvg->priceRef->values['top'];
            $bottom = (float) $fvg->priceRef->values['bottom'];
            $bullish = $fvg->direction === Direction::Bullish;

            for ($i = $fvg->confirmedAtIndex + 1; $i < $n; $i++) {
                // Full fill: a bullish gap (support) fills when price trades down through its bottom;
                // a bearish gap (resistance) fills when price trades up through its top.
                $filled = $bullish ? $rows[$i]['low'] <= $bottom : $rows[$i]['high'] >= $top;
                if (! $filled) {
                    continue;
                }

                $priceRef = PriceRef::level($bullish ? $bottom : $top);
                $factId = FactId::for(FactType::ImbalanceFill, $symbol, $timeframe, $i, $fvg->direction, $priceRef, $dv, $pv, $fvg->factId);

                $facts[] = new Fact(
                    factId: $factId,
                    factType: FactType::ImbalanceFill,
                    symbol: $symbol,
                    timeframe: $timeframe,
                    formedAtIndex: $i,
                    formedAtTs: $rows[$i]['ts'],
                    confirmedAtIndex: $i,
                    confirmedAtTs: $rows[$i]['ts'],
                    direction: $fvg->direction,
                    priceRef: $priceRef,
                    attributes: ['fill' => 'full'],
                    detector: 'fvg_fill',
                    detectorVersion: $dv,
                    paramsVersion: $pv,
                    schemaVersion: $sv,
                    derivedFrom: [$fvg->factId],
                    lifecycleOf: $fvg->factId,
                    derivationRunId: $derivationRunId,
                );
                break; // only the first fill
            }
        }

        return $facts;
    }
}
