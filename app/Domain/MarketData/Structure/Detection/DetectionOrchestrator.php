<?php

namespace App\Domain\MarketData\Structure\Detection;

use App\Domain\MarketData\Structure\Detectors\FvgDetector;
use App\Domain\MarketData\Structure\Detectors\FvgFillDetector;
use App\Domain\MarketData\Structure\Detectors\OrderBlockDetector;
use App\Domain\MarketData\Structure\Detectors\OrderBlockLifecycleDetector;
use App\Domain\MarketData\Structure\Detectors\StructureDetector;
use App\Domain\MarketData\Structure\Detectors\SwingDetector;
use App\Domain\MarketData\Structure\Detectors\SwingFactBuilder;
use App\Domain\MarketData\Structure\Models\DerivationRun;
use App\Domain\MarketData\Structure\Store\FactWriter;

/**
 * Runs the detection layers in order over a bar range and appends their facts under one Derivation
 * Run (docs/smc-engine-clasic/02, 15). MVP chain: Layer 1 (swings) → Layer 2 (structure). Each layer
 * consumes only the facts below it. Idempotent (the writer dedups on content-hash id), so re-running
 * a range is safe.
 */
final class DetectionOrchestrator
{
    public function __construct(
        private readonly SwingDetector $swings,
        private readonly SwingFactBuilder $swingFacts,
        private readonly StructureDetector $structure,
        private readonly FvgDetector $fvg,
        private readonly FvgFillDetector $fvgFill,
        private readonly OrderBlockDetector $orderBlocks,
        private readonly OrderBlockLifecycleDetector $orderBlockLifecycle,
        private readonly FactWriter $writer,
    ) {}

    /**
     * @param  iterable<array-key,mixed>  $bars  ordered oldest→newest; each exposes high/low/close (+ ts)
     */
    public function run(string $symbol, string $timeframe, iterable $bars): DerivationRun
    {
        $bars = is_array($bars) ? $bars : iterator_to_array($bars);
        $swingCfg = config('structure.detectors.swing');

        $run = DerivationRun::create([
            'symbol' => strtoupper($symbol),
            'timeframe' => $timeframe,
            'from_index' => 0,
            'to_index' => max(0, count($bars) - 1),
            'versions' => [
                'schema' => config('structure.schema_version'),
                'swing' => $swingCfg['version'].'/'.$swingCfg['params_version'],
                'structure' => config('structure.detectors.structure.version').'/'.config('structure.detectors.structure.params_version'),
            ],
            'status' => 'running',
        ]);

        // Layer 1 — swings → facts.
        $swings = $this->swings->detect($bars, (int) $swingCfg['internal_strength'], (int) $swingCfg['external_strength']);
        $swingFacts = $this->swingFacts->build($swings, $symbol, $timeframe, (string) $run->id);

        // Layer 2 — structure (BOS/CHoCH) from the swing facts + closes.
        $structureFacts = $this->structure->detect($swingFacts, $bars, $symbol, $timeframe, (string) $run->id);

        // Layer 4 — imbalance (FVG + fill lifecycle) from candle geometry.
        $fvgFacts = $this->fvg->detect($bars, $symbol, $timeframe, (string) $run->id);
        $fillFacts = $this->fvgFill->detect($fvgFacts, $bars, $symbol, $timeframe, (string) $run->id);

        // Layer 5 — order blocks (BOS-anchored) + their mitigation/invalidation lifecycle.
        $obFacts = $this->orderBlocks->detect($structureFacts, $bars, $symbol, $timeframe, (string) $run->id);
        $obLifecycle = $this->orderBlockLifecycle->detect($obFacts, $bars, $symbol, $timeframe, (string) $run->id);

        $written = $this->writer->write([...$swingFacts, ...$structureFacts, ...$fvgFacts, ...$fillFacts, ...$obFacts, ...$obLifecycle]);

        $run->update(['status' => 'completed', 'fact_count' => $written]);

        return $run->fresh();
    }
}
