<?php

namespace App\Livewire\Admin;

use App\Domain\MarketData\Jobs\SyncInstrumentMasterJob;
use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Services\ScripMasterSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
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

    #[Url]
    public string $search = '';

    #[Url]
    public string $source = '';

    #[Url]
    public string $exchange = '';

    #[Url]
    public string $type = '';

    #[Url]
    public string $active = '';

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedSource(): void
    {
        $this->resetPage();
    }

    public function updatedExchange(): void
    {
        $this->resetPage();
    }

    public function updatedType(): void
    {
        $this->resetPage();
    }

    public function updatedActive(): void
    {
        $this->resetPage();
    }

    public function toggleActive(int $id): void
    {
        $instrument = InstrumentMaster::find($id);
        if ($instrument !== null) {
            $instrument->is_active = ! $instrument->is_active;
            $instrument->save();
        }
    }

    /**
     * Refresh one provider's universe. Per-provider on purpose: the single button dispatched a
     * SmartAPI-only job while reporting a generic success, so Kotak silently drifted and Fyers was
     * never imported at all. One provider being unreachable must not block the others, and the
     * operator has to see WHICH one failed.
     */
    public function syncProvider(string $provider): void
    {
        if (! in_array($provider, ScripMasterSyncService::PROVIDERS, true)) {
            return;
        }

        $label = app(ScripMasterSyncService::class)->label($provider);

        SyncInstrumentMasterJob::dispatch($provider);

        // Optimistic marker, so the row shows "running" the moment it is queued rather than looking
        // inert until a worker picks it up.
        Cache::put(SyncInstrumentMasterJob::RESULT_KEY.$provider, [
            'state' => 'queued',
            'message' => $label.' — queued; it refreshes in the background.',
            'at' => now()->toIso8601String(),
        ], now()->addHour());

        session()->flash('status', $label.' sync queued — this page reports the result when it finishes.');
    }

    public function syncAllProviders(): void
    {
        foreach (ScripMasterSyncService::PROVIDERS as $provider) {
            $this->syncProvider($provider);
        }

        session()->flash('status', 'Sync queued for all three providers — each reports its own result below.');
    }

    /**
     * One row per provider: what the master holds for it, when it last changed, and the outcome of
     * its most recent sync. A provider with zero rows is shown as "never synced" rather than being
     * absent — an absent provider is indistinguishable from one nobody thought to add, which is
     * precisely how Fyers went unnoticed.
     *
     * @return array<int, array<string, mixed>>
     */
    private function providerPanel(): array
    {
        $sync = app(ScripMasterSyncService::class);
        $status = $sync->status();

        return array_map(function (string $provider) use ($sync, $status) {
            $last = Cache::get(SyncInstrumentMasterJob::RESULT_KEY.$provider);

            $auto = $sync->lastAutomatic($provider);

            return [
                'key' => $provider,
                'label' => $sync->label($provider),
                'rows' => $status[$provider]['rows'],
                'exchanges' => $status[$provider]['exchanges'],
                'last_synced_at' => $status[$provider]['last_synced_at'],
                'state' => $last['state'] ?? ($status[$provider]['rows'] > 0 ? 'idle' : 'never'),
                'message' => $last['message'] ?? null,
                'trigger' => $last['trigger'] ?? null,
                // Reported separately from the last sync of any kind. A manual click would
                // otherwise be the only evidence on the page, and "someone synced this recently"
                // reads as "the automation is working" — which is exactly the mistake that let two
                // providers drift for twelve days.
                'last_auto_at' => isset($auto['at']) ? CarbonImmutable::parse($auto['at']) : null,
                'last_auto_ok' => $auto['ok'] ?? null,
                'auto_scheduled' => true,
            ];
        }, ScripMasterSyncService::PROVIDERS);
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
            'sources' => InstrumentMaster::query()->distinct()->orderBy('source')->pluck('source'),
            'exchanges' => $scoped()->distinct()->orderBy('exchange')->pluck('exchange'),
            'types' => $scoped()->whereNotNull('instrument_type')->distinct()->orderBy('instrument_type')->pluck('instrument_type'),
            'counts' => $scoped()->selectRaw('exchange, count(*) as c')->groupBy('exchange')->orderBy('exchange')->pluck('c', 'exchange'),
            'total' => $scoped()->count(),
            'providers' => $this->providerPanel(),
        ]);
    }
}
