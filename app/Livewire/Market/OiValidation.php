<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\CommentaryValidation;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * MD-3 Phase 4B — Commentary Accuracy Analytics. Scores every stored commentary
 * signal against the realized session move (+30 min / close) so TradeGenome can
 * measure whether its market-structure reads were predictive. Derive-on-read.
 */
#[Layout('layouts.terminal')]
class OiValidation extends Component
{
    #[Url]
    public string $instrument = 'NIFTY';

    #[Url]
    public string $result = 'all'; // all | Correct | Incorrect

    public function setInstrument(string $i): void
    {
        $this->instrument = $i;
    }

    public function render(CommentaryValidation $validation)
    {
        $instruments = collect(config('marketdata.capture.underlyings', []))->pluck('name');
        $series = $validation->series($this->instrument);
        $accuracy = $validation->accuracy($series);

        $rows = $this->result === 'all'
            ? $series
            : $series->where('result', $this->result)->values();

        return view('livewire.market.oi-validation', [
            'instruments' => $instruments,
            'rows' => $rows,
            'accuracy' => $accuracy,
        ]);
    }
}
