<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Provider\Health\ProviderMasterReadModel;
use Livewire\Component;

/**
 * The single Provider / API Master. Read-only: it reports what is configured, verified and
 * observed, and changes nothing — the reconnect controls that used to live here belong with the
 * feed they act on, not on a page whose job is to tell the truth about every source at once.
 */
final class ProviderMaster extends Component
{
    public function render(ProviderMasterReadModel $master)
    {
        return view('livewire.market.provider-master', ['providers' => $master->rows()]);
    }
}
