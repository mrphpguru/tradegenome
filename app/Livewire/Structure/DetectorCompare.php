<?php

namespace App\Livewire\Structure;

use App\Domain\MarketData\Structure\Analysis\DetectorComparison;
use App\Domain\MarketData\Structure\Models\StructureFact;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Validation-Lab Priority 4 (docs/smc-engine-clasic/27) — detector version comparison. Two params
 * versions coexist in the store; this shows added/removed/changed/kept and, against the reviewed
 * dataset, whether the change improved detection. Makes "Adjust → Rebuild → Compare" measurable.
 */
class DetectorCompare extends Component
{
    #[Url]
    public string $symbol = 'NIFTY';

    #[Url]
    public string $timeframe = 'm5';

    #[Url]
    public string $factType = '';

    #[Url]
    public string $versionA = '';

    #[Url]
    public string $versionB = '';

    public array $symbols = ['NIFTY', 'BANKNIFTY', 'SENSEX', 'CRUDEOIL', 'GOLD', 'NATURALGAS', 'SILVER'];

    public array $timeframes = ['m1', 'm3', 'm5', 'm15', 'm30', 'h1', 'd1'];

    public function mount(): void
    {
        Gate::authorize('manage-learning-assets');
    }

    public function updated($prop): void
    {
        if (in_array($prop, ['symbol', 'timeframe', 'factType'], true)) {
            $this->versionA = $this->versionB = '';
        }
    }

    public function render(DetectorComparison $cmp)
    {
        $base = StructureFact::query()->where('symbol', $this->symbol)->where('timeframe', $this->timeframe);
        $types = (clone $base)->select('fact_type')->distinct()->orderBy('fact_type')->pluck('fact_type');
        $versions = $this->factType !== '' ? $cmp->versions($this->symbol, $this->timeframe, $this->factType) : [];

        $result = ($this->factType !== '' && $this->versionA !== '' && $this->versionB !== '' && $this->versionA !== $this->versionB)
            ? $cmp->compare($this->symbol, $this->timeframe, $this->factType, $this->versionA, $this->versionB)
            : null;

        return view('livewire.structure.detector-compare', compact('types', 'versions', 'result'));
    }
}
