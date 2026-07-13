<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\DataQuality;
use Illuminate\Support\Facades\Artisan;
use Livewire\Component;

/**
 * Data Quality panel — integrity checks across the warehouse, with a Gap-scan action to
 * re-detect missing sessions on demand.
 */
class DataQualityPanel extends Component
{
    public ?string $flash = null;
    public bool $flashOk = false;

    /** Re-scan the watch set for missing trading sessions (market:gap-scan). */
    public function gapScan(): void
    {
        try {
            Artisan::call('market:gap-scan');
            $this->flash = 'Gap scan complete — open gaps refreshed below.';
            $this->flashOk = true;
        } catch (\Throwable $e) {
            $this->flash = 'Gap scan failed: '.$e->getMessage();
            $this->flashOk = false;
        }
    }

    public function render(DataQuality $quality)
    {
        return view('livewire.market.data-quality', $quality->snapshot());
    }
}
