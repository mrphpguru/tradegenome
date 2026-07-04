<?php

namespace App\Domain\MarketData\Structure\Detectors;

use App\Domain\MarketData\Structure\DTOs\Fact;
use App\Domain\MarketData\Structure\DTOs\PriceRef;
use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Enums\FactType;
use App\Domain\MarketData\Structure\Identity\FactId;

/**
 * Layer 5 of the classic candle-SMC Structure engine (docs/smc-engine-clasic/13). The flagship entry
 * object: an Order Block is the last opposing candle before the displacement leg that produced a BOS.
 * Bullish OB = the last DOWN candle before the up-move that broke structure; bearish mirror. It reads
 * the BOS facts (Layer 2) — it does not re-derive structure.
 *
 * The OB anchors to the origin candle (`formed_at`) but only becomes known when its BOS confirms
 * (`confirmed_at = BOS.confirmed_at`), so it is look-ahead-free. `derived_from` = the BOS.
 */
final class OrderBlockDetector
{
    /**
     * @param  Fact[]  $structureFacts  Layer-2 facts (only BOS anchor OBs in the MVP)
     * @param  iterable<array-key,mixed>  $bars  each exposes open/high/low/close (+ ts)
     * @return Fact[]
     */
    public function detect(array $structureFacts, iterable $bars, string $symbol, string $timeframe, ?string $derivationRunId = null): array
    {
        $cfg = config('structure.detectors.order_block');
        $dv = (string) $cfg['version'];
        $pv = (string) $cfg['params_version'];
        $sv = (string) config('structure.schema_version');

        $rows = $this->rows($bars);

        $facts = [];
        foreach ($structureFacts as $bos) {
            if ($bos->factType !== FactType::StructureBos) {
                continue;
            }
            $bullish = $bos->direction === Direction::Bullish;

            // Walk back from the BOS bar for the nearest opposing candle (the OB origin).
            $origin = null;
            for ($j = min($bos->formedAtIndex, count($rows) - 1); $j >= 0; $j--) {
                $down = $rows[$j]['close'] < $rows[$j]['open'];
                $up = $rows[$j]['close'] > $rows[$j]['open'];
                if (($bullish && $down) || (! $bullish && $up)) {
                    $origin = $j;
                    break;
                }
            }
            if ($origin === null) {
                continue;
            }

            $priceRef = PriceRef::zone($rows[$origin]['high'], $rows[$origin]['low']);
            $factId = FactId::for(FactType::OrderflowOrderBlock, $symbol, $timeframe, $origin, $bos->direction, $priceRef, $dv, $pv);

            $facts[] = new Fact(
                factId: $factId,
                factType: FactType::OrderflowOrderBlock,
                symbol: $symbol,
                timeframe: $timeframe,
                formedAtIndex: $origin,
                formedAtTs: $rows[$origin]['ts'],
                confirmedAtIndex: $bos->confirmedAtIndex,
                confirmedAtTs: $bos->confirmedAtTs,
                direction: $bos->direction,
                priceRef: $priceRef,
                attributes: ['origin_bar' => $origin, 'bos_bar' => $bos->confirmedAtIndex],
                detector: 'order_block',
                detectorVersion: $dv,
                paramsVersion: $pv,
                schemaVersion: $sv,
                derivedFrom: [$bos->factId],
                derivationRunId: $derivationRunId,
            );
        }

        return $facts;
    }

    /** @return list<array{open:float,high:float,low:float,close:float,ts:?string}> */
    private function rows(iterable $bars): array
    {
        $rows = [];
        foreach ($bars as $bar) {
            $rows[] = [
                'open' => (float) data_get($bar, 'open'),
                'high' => (float) data_get($bar, 'high'),
                'low' => (float) data_get($bar, 'low'),
                'close' => (float) data_get($bar, 'close'),
                'ts' => data_get($bar, 'ts') !== null ? (string) data_get($bar, 'ts') : null,
            ];
        }

        return $rows;
    }
}
