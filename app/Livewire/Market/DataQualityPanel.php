<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\DataQuality;
use Livewire\Component;

/**
 * Data Quality panel — integrity checks across the warehouse.
 */
class DataQualityPanel extends Component
{
    public ?string $flash = null;

    public bool $flashOk = false;

    public function render(DataQuality $quality)
    {
        return view('livewire.market.data-quality', $quality->snapshot());
    }
}
