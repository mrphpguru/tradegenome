<?php

namespace App\Livewire\Lab;

use App\Domain\MarketData\Structure\Detection\BarNormalizer;
use App\Domain\MarketData\Structure\Models\StructureFact;
use App\Domain\MarketData\Structure\Strategy\FactBacktester;
use App\Domain\MarketData\Structure\Strategy\StructureStrategy;
use App\Domain\Validation\Models\StrategyDefinition;
use Livewire\Component;

/**
 * The Backtest tab for a price-structure (fact-based) strategy inside the existing Strategy detail
 * (todo Phase A — one Strategy Factory, family-routed backtest; not a parallel module). Runs the
 * FactBacktester over stored facts for the strategy's instrument/timeframe — zero candle scanning —
 * and renders trades + headline stats through the same detail surface as every other family.
 */
class StructureBacktestPanel extends Component
{
    public StrategyDefinition $strategy;

    public string $symbol = '';

    public string $timeframe = '';

    public int $recent = 3000;

    public int $factCount = 0;

    public ?array $result = null;

    public ?string $error = null;

    public function mount(StrategyDefinition $strategy): void
    {
        abort_unless($strategy->created_by === null || $strategy->created_by === auth()->id(), 403);
        abort_if(empty($strategy->metadata_json['structure']), 404);

        $this->strategy = $strategy;
        $this->symbol = strtoupper((string) ($strategy->instrument_scope[0] ?? ''));
        $this->timeframe = (string) $strategy->timeframe;
        $this->factCount = StructureFact::query()->where('symbol', $this->symbol)->where('timeframe', $this->timeframe)->count();
    }

    public function run(BarNormalizer $normalizer, FactBacktester $backtester): void
    {
        $this->error = null;
        $this->result = null;

        $bars = $normalizer->loadRecent($this->symbol, $this->timeframe, $this->recent);
        if ($bars === []) {
            $this->error = "No candles for {$this->symbol} {$this->timeframe}.";

            return;
        }
        if ($this->factCount === 0) {
            $this->error = "No structure facts yet. Backfill first:  php artisan structure:build {$this->symbol} {$this->timeframe} --recent={$this->recent}";

            return;
        }

        $spec = StructureStrategy::fromArray($this->strategy->metadata_json['structure']);
        $this->result = $backtester->run($spec, $this->symbol, $this->timeframe, $bars);
    }

    public function render()
    {
        return view('livewire.lab.structure-backtest-panel');
    }
}
