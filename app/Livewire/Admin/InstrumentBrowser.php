<?php

namespace App\Livewire\Admin;

use App\Domain\MarketData\Jobs\SyncInstrumentMasterJob;
use App\Domain\MarketData\Models\InstrumentMaster;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Super-admin instrument-master browser (MD-1). Read/search/filter over the global
 * instrument registry plus a per-row active toggle and a queued re-sync. This is
 * system/reference data — NOT user-scoped — which is exactly why it's admin-only;
 * every trader surface stays user_id-scoped. Route is gated by the super-admin
 * middleware, so authorization does not live here.
 */
class InstrumentBrowser extends Component
{
    use WithPagination;

    #[Url] public string $search = '';
    #[Url] public string $source = '';
    #[Url] public string $exchange = '';
    #[Url] public string $type = '';
    #[Url] public string $active = '';

    public function updatedSearch(): void { $this->resetPage(); }
    public function updatedSource(): void { $this->resetPage(); }
    public function updatedExchange(): void { $this->resetPage(); }
    public function updatedType(): void { $this->resetPage(); }
    public function updatedActive(): void { $this->resetPage(); }

    public function toggleActive(int $id): void
    {
        $instrument = InstrumentMaster::find($id);
        if ($instrument !== null) {
            $instrument->is_active = ! $instrument->is_active;
            $instrument->save();
        }
    }

    public function syncNow(): void
    {
        SyncInstrumentMasterJob::dispatch();
        session()->flash('status', 'Instrument sync queued — it refreshes in the background (needs the queue worker running).');
    }

    public function render()
    {
        $instruments = InstrumentMaster::query()
            ->when($this->search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('symbol', 'like', "%{$this->search}%")
                ->orWhere('name', 'like', "%{$this->search}%")))
            ->when($this->source !== '', fn ($q) => $q->where('source', $this->source))
            ->when($this->exchange !== '', fn ($q) => $q->where('exchange', $this->exchange))
            ->when($this->type !== '', fn ($q) => $q->where('instrument_type', $this->type))
            ->when($this->active !== '', fn ($q) => $q->where('is_active', $this->active === '1'))
            ->orderBy('source')
            ->orderBy('exchange')
            ->orderBy('symbol')
            ->paginate(25);

        // Exchange chips / type list respect the chosen source (the two sources use
        // different segment-naming conventions, so mixing them is confusing).
        $scoped = fn () => InstrumentMaster::query()->when($this->source !== '', fn ($q) => $q->where('source', $this->source));

        return view('livewire.admin.instrument-browser', [
            'instruments' => $instruments,
            'sources'     => InstrumentMaster::query()->distinct()->orderBy('source')->pluck('source'),
            'exchanges'   => $scoped()->distinct()->orderBy('exchange')->pluck('exchange'),
            'types'       => $scoped()->whereNotNull('instrument_type')->distinct()->orderBy('instrument_type')->pluck('instrument_type'),
            'counts'      => $scoped()->selectRaw('exchange, count(*) as c')->groupBy('exchange')->orderBy('exchange')->pluck('c', 'exchange'),
            'total'       => $scoped()->count(),
        ]);
    }
}
