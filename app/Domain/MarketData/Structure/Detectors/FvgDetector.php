<?php

namespace App\Domain\MarketData\Structure\Detectors;

use App\Domain\MarketData\Structure\DTOs\Fact;
use App\Domain\MarketData\Structure\DTOs\PriceRef;
use App\Domain\MarketData\Structure\Enums\Direction;
use App\Domain\MarketData\Structure\Enums\FactType;
use App\Domain\MarketData\Structure\Identity\FactId;

/**
 * Layer 4 of the classic candle-SMC Structure engine (docs/smc-engine-clasic/12). Detects Fair Value
 * Gaps — three-bar price inefficiencies. Bullish FVG: `high[i-1] < low[i+1]` (the middle bar's
 * expansion left a gap); bearish mirror. `price_ref` is the gap zone; it forms on the middle bar and
 * is knowable on bar `i+1` (no look-ahead). Pure candle geometry; no lower-layer facts required.
 */
final class FvgDetector
{
    /**
     * @param  iterable<array-key,mixed>  $bars  ordered oldest→newest; each exposes high/low (+ ts)
     * @return Fact[]
     */
    public function detect(iterable $bars, string $symbol, string $timeframe, ?string $derivationRunId = null): array
    {
        $cfg = config('structure.detectors.fvg');
        $dv = (string) $cfg['version'];
        $pv = (string) $cfg['params_version'];
        $sv = (string) config('structure.schema_version');
        $minGap = (float) $cfg['min_gap'];

        $rows = [];
        foreach ($bars as $bar) {
            $rows[] = [
                'high' => (float) data_get($bar, 'high'),
                'low' => (float) data_get($bar, 'low'),
                'ts' => data_get($bar, 'ts') !== null ? (string) data_get($bar, 'ts') : null,
            ];
        }

        $facts = [];
        for ($i = 1, $n = count($rows); $i < $n - 1; $i++) {
            $prev = $rows[$i - 1];
            $next = $rows[$i + 1];

            // Bullish gap: prior high below next low.
            if ($prev['high'] < $next['low'] && ($next['low'] - $prev['high']) >= $minGap) {
                $facts[] = $this->fvg($i, $rows[$i]['ts'], Direction::Bullish, $next['low'], $prev['high'], $symbol, $timeframe, $dv, $pv, $sv, $derivationRunId);
            }
            // Bearish gap: prior low above next high.
            elseif ($prev['low'] > $next['high'] && ($prev['low'] - $next['high']) >= $minGap) {
                $facts[] = $this->fvg($i, $rows[$i]['ts'], Direction::Bearish, $prev['low'], $next['high'], $symbol, $timeframe, $dv, $pv, $sv, $derivationRunId);
            }
        }

        return $facts;
    }

    private function fvg(int $i, ?string $ts, Direction $dir, float $top, float $bottom, string $symbol, string $tf, string $dv, string $pv, string $sv, ?string $runId): Fact
    {
        $priceRef = PriceRef::zone($top, $bottom);
        $factId = FactId::for(FactType::ImbalanceFvg, $symbol, $tf, $i, $dir, $priceRef, $dv, $pv);

        return new Fact(
            factId: $factId,
            factType: FactType::ImbalanceFvg,
            symbol: $symbol,
            timeframe: $tf,
            formedAtIndex: $i,
            formedAtTs: $ts,
            confirmedAtIndex: $i + 1,     // the third bar confirms the gap
            confirmedAtTs: null,
            direction: $dir,
            priceRef: $priceRef,
            attributes: ['gap' => round($top - $bottom, 6)],
            detector: 'fvg',
            detectorVersion: $dv,
            paramsVersion: $pv,
            schemaVersion: $sv,
            derivationRunId: $runId,
        );
    }
}
