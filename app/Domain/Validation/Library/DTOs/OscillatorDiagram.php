<?php

namespace App\Domain\Validation\Library\DTOs;

/**
 * Geometry for an oscillator "setup at a glance" (RSI-style): a 0–100 sub-panel with the indicator
 * curve, its overbought/oversold bands, and a faint midline. Pure; no market data. Consumed by the
 * rsi-diagram blade partial. Illustration spec:
 *   type: 'oscillator', rsi: [v,…] (0–100), bands: [{level, kind, text}]
 */
final readonly class OscillatorDiagram
{
    /**
     * @param  array<int,array{y:float,x1:float,x2:float,labelX:float,kind:string,text:string}>  $bands
     * @param  array<int,array{y:float,x1:float,x2:float}>  $gridlines
     */
    public function __construct(
        public float $width,
        public float $height,
        public string $line,
        public array $bands,
        public array $gridlines,
    ) {}

    /**
     * @param  array<string,mixed>  $illustration
     */
    public static function fromIllustration(array $illustration, float $width = 480.0, float $height = 200.0): ?self
    {
        $values = array_values($illustration['rsi'] ?? []);
        if ($values === []) {
            return null;
        }
        $bandsIn = array_values($illustration['bands'] ?? []);

        $plotLeft = 16.0;
        $plotTop = 14.0;
        $plotBottom = $height - 16.0;
        $plotRight = $width - 170.0; // reserve the right margin for band labels

        // Fixed 0–100 axis (that's the whole point of an oscillator).
        $y = fn (float $v): float => round($plotTop + (100.0 - max(0.0, min(100.0, $v))) / 100.0 * ($plotBottom - $plotTop), 1);

        $n = count($values);
        $coords = [];
        foreach ($values as $i => $v) {
            $x = $n === 1 ? $plotLeft : $plotLeft + $i / ($n - 1) * ($plotRight - $plotLeft);
            $coords[] = round($x, 1).','.$y((float) $v);
        }

        $bands = [];
        foreach ($bandsIn as $b) {
            if (! isset($b['level'])) {
                continue;
            }
            $bands[] = [
                'y' => $y((float) $b['level']),
                'x1' => $plotLeft,
                'x2' => $plotRight,
                'labelX' => $plotRight + 6.0,
                'kind' => (string) ($b['kind'] ?? 'reference'),
                'text' => (string) ($b['text'] ?? ''),
            ];
        }

        // Faint 50 midline for orientation.
        $gridlines = [['y' => $y(50.0), 'x1' => $plotLeft, 'x2' => $plotRight]];

        return new self($width, $height, implode(' ', $coords), $bands, $gridlines);
    }
}
