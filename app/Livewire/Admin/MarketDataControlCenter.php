<?php

namespace App\Livewire\Admin;

use App\Domain\MarketData\ControlCenter\ControlCenterReadModel;
use App\Domain\MarketData\MarketServices\StorageEstimator;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Market Data Control Center — SLICE A · OBSERVE
 * (docs/api-work/MARKET_DATA_CONTROL_CENTER.md).
 *
 * READ-ONLY BY CONSTRUCTION. There is not a single write in this component, and that is the point
 * of shipping observation first: an operator who cannot yet see the platform's true state has no
 * basis for changing it. Controls arrive in slice B behind the write pipeline
 * (propose → estimate → confirm → audit → apply), never as bare saves.
 *
 * It answers, without a SQL client: what is registered, who supplies it, what is being collected,
 * what is deliberately off, whether it is actually arriving, and what it costs per day.
 */
#[Layout('components.app-layout')]
class MarketDataControlCenter extends Component
{
    #[Url] public string $grain = ControlCenterReadModel::GRAIN_PRODUCT;

    #[Url] public string $search = '';

    #[Url] public string $venue = '';

    #[Url] public string $kind = '';

    /** Expanded row, as "grain:id" — one at a time, so the list stays visible for comparison. */
    public ?string $expanded = null;

    public string $tab = 'providers';

    public function setGrain(string $grain): void
    {
        $this->grain = in_array($grain, [
            ControlCenterReadModel::GRAIN_ASSET,
            ControlCenterReadModel::GRAIN_PRODUCT,
            ControlCenterReadModel::GRAIN_INSTRUMENT,
        ], true) ? $grain : ControlCenterReadModel::GRAIN_PRODUCT;

        $this->expanded = null;
    }

    public function toggle(string $key): void
    {
        $this->expanded = $this->expanded === $key ? null : $key;
        $this->tab = 'providers';
    }

    public function setTab(string $tab): void
    {
        $this->tab = $tab;
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'venue', 'kind']);
    }

    public function render(ControlCenterReadModel $readModel, StorageEstimator $estimator)
    {
        $rows = $readModel->rows($this->grain, [
            'search' => $this->search,
            'venue' => $this->venue,
            'kind' => $this->kind,
        ]);

        return view('livewire.admin.market-data-control-center', [
            'rows' => $rows,
            'venues' => DB::table('exchanges')->orderBy('code')->pluck('code'),
            'kinds' => DB::table('products')->distinct()->orderBy('kind')->pluck('kind'),
            'platform' => $estimator->platformTotal(),
            'budgetRows' => (int) config('marketdata.control_center.daily_row_budget', 12_000_000),
            'detail' => $this->expanded !== null ? $this->detailFor($this->expanded) : null,
        ]);
    }

    /**
     * Detail for the expanded row. Loaded on demand rather than for every row — the table renders
     * thousands of rows and must not pay for detail nobody opened.
     *
     * @return array<string, mixed>
     */
    private function detailFor(string $key): array
    {
        [$grain, $id] = explode(':', $key) + [null, null];
        $id = (int) $id;

        $instrumentIds = $grain === ControlCenterReadModel::GRAIN_PRODUCT
            ? DB::table('instruments')->where('product_id', $id)->pluck('id')
            : collect([$id]);

        return [
            'grain' => $grain,
            'id' => $id,
            'providers' => $this->providerRows($instrumentIds->all()),
            'policies' => $grain === ControlCenterReadModel::GRAIN_PRODUCT
                ? DB::table('collection_policies')->where('scope_type', 'product')->where('scope_id', $id)->get()
                : collect(),
            'capabilities' => DB::table('provider_capabilities')->orderBy('provider')->orderBy('fact_type')->get(),
            'instruments' => DB::table('instruments')->whereIn('id', $instrumentIds)
                ->orderBy('expiry_date')->limit(25)
                ->get(['id', 'canonical_key', 'expiry_date', 'is_active']),
        ];
    }

    /**
     * Provider coverage for the expanded entity. `unmapped` is a first-class state, not an empty
     * row: it means the provider does not list this instrument, which is a market fact rather than
     * a failure — and the distinction is what stops an operator hunting a bug that isn't one.
     *
     * @return array<int, array<string, mixed>>
     */
    private function providerRows(array $instrumentIds): array
    {
        $known = DB::table('provider_capabilities')->distinct()->pluck('provider');

        $mapped = DB::table('provider_instrument_map')
            ->whereIn('instrument_id', $instrumentIds)
            ->groupBy('provider')
            ->get([
                'provider',
                DB::raw('COUNT(*) as mapped'),
                DB::raw('SUM(is_active) as active'),
                DB::raw('MAX(last_verified_at) as last_verified_at'),
            ])
            ->keyBy('provider');

        $total = count($instrumentIds);

        return $known->map(function (string $provider) use ($mapped, $total) {
            $row = $mapped->get($provider);

            return [
                'provider' => $provider,
                'mapped' => (int) ($row->mapped ?? 0),
                'active' => (int) ($row->active ?? 0),
                'total' => $total,
                'last_verified_at' => $row->last_verified_at ?? null,
                'state' => match (true) {
                    $row === null => 'unmapped',
                    (int) $row->active === 0 => 'disabled',
                    (int) $row->mapped < $total => 'partial',
                    default => 'enabled',
                },
            ];
        })->all();
    }
}
