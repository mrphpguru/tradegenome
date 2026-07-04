<?php

namespace App\Domain\Validation\Library\DTOs;

/**
 * Pure geometry for a strategy's "setup at a glance" diagram — turns an authored illustration spec
 * (candles + horizontal levels + indicator line-series) into SVG pixel coordinates the Detail blade
 * draws directly. No charting library, no market data: a clean, idealized picture of the pattern so
 * a beginner can *see* the logic. Deterministic and unit-testable.
 *
 * Illustration spec shape:
 *   candles: [ {o,h,l,c, label?}, … ]                         (price-action patterns)
 *   lines:   [ {name, color: fast|slow|trend, points:[p,…]} ] (moving averages / indicator series)
 *   levels:  [ {kind: entry|stop|target|reference, price, text}, … ]
 */
final readonly class SetupDiagram
{
    /**
     * @param  array<int,array{wickX:float,wickTop:float,wickBottom:float,bodyLeft:float,bodyWidth:float,bodyTop:float,bodyHeight:float,up:bool,labelX:float,label:?string}>  $candles
     * @param  array<int,array{y:float,x1:float,x2:float,labelX:float,kind:string,text:string}>  $levels
     * @param  array<int,array{color:string,name:string,points:string,labelX:float,labelY:float}>  $lines
     */
    public function __construct(
        public float $width,
        public float $height,
        public float $labelBaseline,
        public array $candles,
        public array $levels,
        public array $lines = [],
    ) {}

    /**
     * @param  array<string,mixed>  $illustration
     */
    public static function fromIllustration(array $illustration, float $width = 480.0, float $height = 220.0): ?self
    {
        $candlesIn = array_values($illustration['candles'] ?? []);
        $linesIn = array_values($illustration['lines'] ?? []);
        if ($candlesIn === [] && $linesIn === []) {
            return null;
        }
        $levelsIn = array_values($illustration['levels'] ?? []);

        $plotLeft = 16.0;
        $plotTop = 16.0;
        $plotBottom = $height - 30.0;
        $plotRight = $width - 150.0; // reserve the right margin for level / line labels

        // Price bounds over every candle, level and line point, padded so nothing hugs the edge.
        $prices = [];
        foreach ($candlesIn as $c) {
            $prices[] = (float) $c['h'];
            $prices[] = (float) $c['l'];
        }
        foreach ($levelsIn as $l) {
            if (isset($l['price'])) {
                $prices[] = (float) $l['price'];
            }
        }
        foreach ($linesIn as $line) {
            foreach ($line['points'] ?? [] as $p) {
                $prices[] = (float) $p;
            }
        }
        $pMax = max($prices);
        $pMin = min($prices);
        $pad = (($pMax - $pMin) ?: 1.0) * 0.08;
        $pMax += $pad;
        $pMin -= $pad;
        $range = ($pMax - $pMin) ?: 1.0;

        $y = fn (float $p): float => round($plotTop + ($pMax - $p) / $range * ($plotBottom - $plotTop), 1);

        // Candles (only when present) sit at slot centres.
        $candles = [];
        if ($candlesIn !== []) {
            $slot = ($plotRight - $plotLeft) / count($candlesIn);
            $bodyW = $slot * 0.5;
            foreach ($candlesIn as $i => $c) {
                $cx = $plotLeft + $slot * ($i + 0.5);
                $bodyTop = $y(max((float) $c['o'], (float) $c['c']));
                $bodyBottom = $y(min((float) $c['o'], (float) $c['c']));

                $candles[] = [
                    'wickX' => round($cx, 1),
                    'wickTop' => $y((float) $c['h']),
                    'wickBottom' => $y((float) $c['l']),
                    'bodyLeft' => round($cx - $bodyW / 2, 1),
                    'bodyWidth' => round($bodyW, 1),
                    'bodyTop' => $bodyTop,
                    'bodyHeight' => round(max(1.5, $bodyBottom - $bodyTop), 1),
                    'up' => (float) $c['c'] >= (float) $c['o'],
                    'labelX' => round($cx, 1),
                    'label' => isset($c['label']) ? (string) $c['label'] : null,
                ];
            }
        }

        // Line series span the plot width evenly (first point at the left, last at the right).
        $lines = [];
        foreach ($linesIn as $line) {
            $pts = array_values($line['points'] ?? []);
            $n = count($pts);
            if ($n === 0) {
                continue;
            }
            $coords = [];
            foreach ($pts as $i => $p) {
                $lx = $n === 1 ? $plotLeft : $plotLeft + $i / ($n - 1) * ($plotRight - $plotLeft);
                $coords[] = round($lx, 1).','.$y((float) $p);
            }
            $lastX = $n === 1 ? $plotLeft : $plotRight;
            $lines[] = [
                'color' => (string) ($line['color'] ?? 'trend'),
                'name' => (string) ($line['name'] ?? ''),
                'points' => implode(' ', $coords),
                'labelX' => round($lastX + 4, 1),
                'labelY' => $y((float) end($pts)) + 3.0,
            ];
        }

        $levels = [];
        foreach ($levelsIn as $l) {
            if (! isset($l['price'])) {
                continue;
            }
            $levels[] = [
                'y' => $y((float) $l['price']),
                'x1' => $plotLeft,
                'x2' => $plotRight,
                'labelX' => $plotRight + 6.0,
                'kind' => (string) ($l['kind'] ?? 'reference'),
                'text' => (string) ($l['text'] ?? ''),
            ];
        }

        return new self($width, $height, $height - 12.0, $candles, $levels, $lines);
    }
}
