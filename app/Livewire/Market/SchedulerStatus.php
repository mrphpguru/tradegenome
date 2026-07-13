<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\SchedulerHealth;
use Livewire\Component;

/**
 * Scheduler Health panel — confirms the every-minute capture + sync jobs are actually
 * firing, inferred from the freshest artifact each writes. Read-only.
 */
class SchedulerStatus extends Component
{
    public function render(SchedulerHealth $health)
    {
        return view('livewire.market.scheduler-status', $health->snapshot());
    }
}
