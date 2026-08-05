<?php

namespace App\Livewire\Admin;

use App\Domain\MarketData\ControlCenter\CollectionPolicyWriter;
use App\Domain\MarketData\ControlCenter\ControlCenterReadModel;
use App\Domain\MarketData\ControlCenter\MarketUniverseService;
use App\Domain\MarketData\ControlCenter\PolicyChangeSet;
use App\Domain\MarketData\ControlCenter\PolicyWarning;
use App\Domain\MarketData\MarketServices\StorageEstimator;
use App\Domain\MarketData\Identity\Services\PrimaryIdentityEnsurer;
use App\Domain\MarketData\Onboard\CollectingPackagesReadModel;
use App\Domain\MarketData\Onboard\MarketOnboardService;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Market Data Control Center shell — platform meter, collecting list, advanced browser.
 * Onboard UI lives in {@see MarketOnboardWizard} so ticks/search do not re-render this tree.
 *
 * @see docs/api-work/MARKET_ONBOARD_PAGE.md
 * @see docs/api-work/MARKET_DATA_CONTROL_CENTER.md
 */
#[Layout('components.app-layout')]
class MarketDataControlCenter extends Component
{
    #[Url]
    public string $grain = ControlCenterReadModel::GRAIN_PRODUCT;

    #[Url]
    public string $search = '';

    #[Url]
    public string $venue = '';

    #[Url]
    public string $kind = '';

    #[Url]
    public string $sort = 'name';

    #[Url]
    public string $direction = 'asc';

    public ?string $expanded = null;

    public string $tab = 'providers';

    public bool $showAdvanced = false;

    /** @var array<string, mixed>|null */
    public ?array $proposal = null;

    public string $confirmName = '';

    public bool $acknowledgeBudget = false;

    public string $changeReason = '';

    /** Search / sort for the Currently collecting card — separate from the advanced browser. */
    public string $collectingSearch = '';

    public string $collectingSort = 'name';

    public string $collectingDirection = 'asc';

    /** Venue tab for the collecting list. Empty = all venues. */
    public string $collectingVenue = '';

    public function filterCollectingVenue(string $venue): void
    {
        $this->collectingVenue = $this->collectingVenue === $venue ? '' : $venue;
    }

    #[On('market-onboarded')]
    public function refreshAfterOnboard(PrimaryIdentityEnsurer $primaryIdentities): void
    {
        // Heal TG identities / parent links HERE rather than in render(): healing is a write, and a
        // write on every GET made simply viewing the page mutate provider_instrument_map. An onboard
        // is the only thing that can create an unlinked contract, so this is where it belongs.
        $primaryIdentities->healFamilyLinks();
    }

    public function sortCollectingBy(string $column): void
    {
        if (! in_array($column, CollectingPackagesReadModel::SORTABLE, true)) {
            return;
        }

        [$this->collectingSort, $this->collectingDirection] = $column === $this->collectingSort
            ? [$column, $this->collectingDirection === 'asc' ? 'desc' : 'asc']
            : [$column, 'asc'];
    }

    public function clearCollectingSearch(): void
    {
        $this->collectingSearch = '';
    }

    public function sortBy(string $column): void
    {
        if (! in_array($column, ControlCenterReadModel::SORTABLE, true)) {
            return;
        }

        [$this->sort, $this->direction] = $column === $this->sort
            ? [$column, $this->direction === 'asc' ? 'desc' : 'asc']
            : [$column, 'asc'];
    }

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

    public function proposeToggle(string $scopeType, int $scopeId, string $factType, bool $enable, CollectionPolicyWriter $writer): void
    {
        $set = $writer->propose($scopeType, $scopeId, [
            $factType => ['is_active' => $enable],
        ]);

        $this->setProposal($set);
        $this->changeReason = '';
    }

    public function proposeCadence(string $scopeType, int $scopeId, string $factType, int $cadence, CollectionPolicyWriter $writer): void
    {
        $this->setProposal($writer->propose($scopeType, $scopeId, [
            $factType => ['cadence_seconds' => max(1, $cadence)],
        ]));
    }

    /**
     * The confirm panel renders inside the advanced partial, so a proposal raised while that
     * section is collapsed would be invisible and unconfirmable — force it open.
     */
    private function setProposal(PolicyChangeSet $set): void
    {
        $this->proposal = $set->isEmpty() ? null : $this->serialise($set);
        $this->confirmName = '';
        $this->acknowledgeBudget = false;

        if ($this->proposal !== null) {
            $this->showAdvanced = true;
        }
    }

    public function discardProposal(): void
    {
        $this->reset(['proposal', 'confirmName', 'acknowledgeBudget', 'changeReason']);
    }

    public function confirm(CollectionPolicyWriter $writer): void
    {
        if ($this->proposal === null) {
            return;
        }

        $set = $writer->propose(
            $this->proposal['scope_type'],
            $this->proposal['scope_id'],
            $this->proposal['desired'],
        );

        if ($set->isEmpty()) {
            $this->discardProposal();
            session()->flash('status', 'Nothing to apply — the configuration already matches.');

            return;
        }

        if ($set->isBlocked()) {
            $this->addError('proposal', 'This change cannot be applied — no capable provider.');

            return;
        }

        if ($set->requiresTypedConfirmation() && trim($this->confirmName) !== $set->scopeLabel) {
            $this->addError('confirmName', 'Type the exact name to confirm permanent data loss.');

            return;
        }

        if ($set->requiresBudgetAcknowledgement() && ! $this->acknowledgeBudget) {
            $this->addError('acknowledgeBudget', 'Acknowledge the budget breach to proceed.');

            return;
        }

        $writer->apply($set, auth()->id(), $this->changeReason !== '' ? $this->changeReason : null);

        $this->discardProposal();
        session()->flash('status', 'Applied — '.$set->summary());
    }

    public function revertChange(int $changeId, CollectionPolicyWriter $writer): void
    {
        try {
            $writer->revert($changeId, auth()->id());
            session()->flash('status', 'Reverted change #'.$changeId.'.');
        } catch (\Throwable $e) {
            $this->addError('proposal', $e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function serialise(PolicyChangeSet $set): array
    {
        $desired = [];
        foreach ($set->changes as $change) {
            $desired[$change['fact_type']] = ['is_active' => (bool) $change['after']['is_active']]
                + array_filter([
                    'cadence_seconds' => $change['after']['cadence_seconds'] ?? null,
                ], fn ($v) => $v !== null);
        }

        return [
            'scope_type' => $set->scopeType,
            'scope_id' => $set->scopeId,
            'scope_label' => $set->scopeLabel,
            'desired' => $desired,
            'summary' => $set->summary(),
            'rows_before' => $set->rowsBefore,
            'rows_after' => $set->rowsAfter,
            'rows_delta_label' => $set->rowsDeltaLabel(),
            'bytes_delta_label' => $set->bytesDeltaLabel(),
            'percent_delta' => $set->percentDelta(),
            'requires_typed' => $set->requiresTypedConfirmation(),
            'requires_budget' => $set->requiresBudgetAcknowledgement(),
            'blocked' => $set->isBlocked(),
            'changes' => $set->changes,
            'warnings' => array_map(fn (PolicyWarning $w) => $w->toArray() + ['tone' => $w->toneClass()], $set->warnings),
        ];
    }

    public function toggleMarket(int $assetId, bool $enable, MarketUniverseService $universe): void
    {
        $n = $universe->setMarketCollecting(
            $assetId,
            $enable,
            (int) auth()->id(),
            $enable ? 'Market collection ON (control center)' : 'Market collection OFF (control center)',
        );

        session()->flash(
            'status',
            $enable
                ? "Market collection enabled ({$n} policies)."
                : "Market collection stopped ({$n} policies). Identities and history kept.",
        );
    }

    public function seedUniverseFromConfig(MarketUniverseService $universe): void
    {
        $counts = $universe->seedFromCaptureConfig();
        session()->flash(
            'status',
            sprintf(
                'Seeded option_chain policies: created=%d updated=%d enabled=%d disabled=%d',
                $counts['created'], $counts['updated'], $counts['enabled'], $counts['disabled'],
            ),
        );
    }

    public function stopPackage(int $policyId, MarketOnboardService $onboard): void
    {
        $onboard->setPackageCollecting($policyId, false, (int) auth()->id());
        session()->flash('status', 'Stopped collecting. History and identities kept.');
    }

    public function resumePackage(int $policyId, MarketOnboardService $onboard): void
    {
        $onboard->setPackageCollecting($policyId, true, (int) auth()->id());
        session()->flash('status', 'Resumed collecting.');
    }

    /** Hand an already-collecting instrument to the wizard, which doubles as the editor. */
    public function editInstrument(string $symbol, string $venue): void
    {
        $this->dispatch('edit-instrument', symbol: $symbol, venue: $venue);
    }

    public function render(
        ControlCenterReadModel $readModel,
        StorageEstimator $estimator,
        CollectingPackagesReadModel $collecting,
    ) {
        $rows = $this->showAdvanced
            ? $readModel->rows($this->grain, [
                'search' => $this->search,
                'venue' => $this->venue,
                'kind' => $this->kind,
            ], $this->sort, $this->direction)
            : collect();

        $collectingRows = $collecting->rows(
            $this->collectingSearch,
            $this->collectingSort,
            $this->collectingDirection,
        );

        // Venue tabs are derived from what is actually collecting, so a venue appears the moment
        // its first instrument is onboarded and disappears when the last one goes. Counts come from
        // the UNFILTERED set — a tab that always showed its own filtered count would read "1" for
        // every venue and tell the operator nothing.
        $collectingVenues = [];
        foreach ($collectingRows as $row) {
            $venueCode = $row['venue'] !== '' ? $row['venue'] : '—';
            $collectingVenues[$venueCode] = ($collectingVenues[$venueCode] ?? 0) + 1;
        }
        ksort($collectingVenues);

        if ($this->collectingVenue !== '') {
            $collectingRows = array_values(array_filter(
                $collectingRows,
                fn (array $row) => ($row['venue'] !== '' ? $row['venue'] : '—') === $this->collectingVenue,
            ));
        }

        return view('livewire.admin.market-data-control-center', [
            'rows' => $rows,
            'collectingRows' => $collectingRows,
            'collectingVenues' => $collectingVenues,
            'markets' => $this->showAdvanced ? $readModel->marketUniverseRows() : collect(),
            'venues' => $this->showAdvanced
                ? DB::table('exchanges')->orderBy('code')->pluck('code')
                : collect(),
            'kinds' => $this->showAdvanced
                ? DB::table('products')->distinct()->orderBy('kind')->pluck('kind')
                : collect(),
            'platform' => $estimator->platformTotal(),
            'budgetRows' => (int) config('marketdata.control_center.daily_row_budget', 12_000_000),
            'detail' => $this->showAdvanced && $this->expanded !== null
                ? $this->detailFor($this->expanded)
                : null,
            'auditTrail' => DB::table('policy_changes as c')
                ->leftJoin('users as u', 'u.id', '=', 'c.applied_by')
                ->orderByDesc('c.applied_at')->limit(10)
                ->get(['c.id', 'c.summary', 'c.rows_before', 'c.rows_after', 'c.applied_at',
                    'c.reverted_at', 'c.reason', 'u.name as operator']),
        ]);
    }

    /** @return array<string, mixed> */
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

    /** @return array<int, array<string, mixed>> */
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
