<?php

namespace App\Domain\Validation\Library\DTOs;

/**
 * Geometry for an options payoff "setup at a glance": profit/loss versus the underlying at expiry —
 * the shape that defines a strategy (e.g. the iron-condor trapezoid). Pure; no market data. Consumed
 * by the payoff-diagram blade partial. Illustration spec:
 *   type: 'payoff', payoff: [pnl,…] (evenly spaced prices), zone: {from,to} (max-profit indices),
 *   labels: [{atFrac, kind, text}]
 */
final readonly class PayoffDiagram
{
    /**
     * @param  array{x:float,y:float,width:float,height:float}|null  $profitZone
     * @param  array<int,array{x:float,y:float,kind:string,text:string,anchor:string}>  $labels
     */
    public function __construct(
        public float $width,
        public float $height,
        public float $zeroY,
        public float $axisX1,
        public float $axisX2,
        public string $line,
        public ?array $profitZone,
        public array $labels,
    ) {}

    /**
     * @param  array<string,mixed>  $illustration
     */
    public static function fromIllustration(array $illustration, float $width = 480.0, float $height = 200.0): ?self
    {
        $pnl = array_values($illustration['payoff'] ?? []);
        if ($pnl === []) {
            return null;
        }

        $plotLeft = 16.0;
        $plotTop = 22.0;
        $plotBottom = $height - 22.0;
        $plotRight = $width - 40.0;

        $vals = array_map('floatval', $pnl);
        $pMax = max($vals + [0.0]);
        $pMin = min($vals + [0.0]);
        $pad = (($pMax - $pMin) ?: 1.0) * 0.12;
        $pMax += $pad;
        $pMin -= $pad;
        $range = ($pMax - $pMin) ?: 1.0;

        $y = fn (float $v): float => round($plotTop + ($pMax - $v) / $range * ($plotBottom - $plotTop), 1);
        $n = count($vals);
        $x = fn (int $i): float => round($n === 1 ? $plotLeft : $plotLeft + $i / ($n - 1) * ($plotRight - $plotLeft), 1);

        $coords = [];
        foreach ($vals as $i => $v) {
            $coords[] = $x($i).','.$y($v);
        }

        // Shaded max-profit zone (between the short strikes).
        $profitZone = null;
        if (isset($illustration['zone']['from'], $illustration['zone']['to'])) {
            $from = (int) $illustration['zone']['from'];
            $to = (int) $illustration['zone']['to'];
            $zx1 = $x($from);
            $zx2 = $x($to);
            $zTop = $y($pMax - $pad); // top of the profit hump area
            $profitZone = ['x' => $zx1, 'y' => $zTop, 'width' => round($zx2 - $zx1, 1), 'height' => round($y(0.0) - $zTop, 1)];
        }

        $labels = [];
        foreach (array_values($illustration['labels'] ?? []) as $l) {
            $atFrac = (float) ($l['atFrac'] ?? 0.5);
            $kind = (string) ($l['kind'] ?? 'reference');
            $labels[] = [
                'x' => round($plotLeft + $atFrac * ($plotRight - $plotLeft), 1),
                'y' => $kind === 'target' ? $plotTop + 4.0 : $plotBottom - 2.0,
                'kind' => $kind,
                'text' => (string) ($l['text'] ?? ''),
                'anchor' => $atFrac <= 0.12 ? 'start' : ($atFrac >= 0.88 ? 'end' : 'middle'),
            ];
        }

        return new self($width, $height, $y(0.0), $plotLeft, $plotRight, implode(' ', $coords), $profitZone, $labels);
    }
}
