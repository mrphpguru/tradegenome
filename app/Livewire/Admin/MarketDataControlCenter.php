<?php

namespace App\Livewire\Admin;

use App\Domain\MarketData\ControlCenter\CollectionPolicyWriter;
use App\Domain\MarketData\ControlCenter\ControlCenterReadModel;
use App\Domain\MarketData\ControlCenter\MarketUniverseService;
use App\Domain\MarketData\ControlCenter\PolicyChangeSet;
use App\Domain\MarketData\ControlCenter\PolicyWarning;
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
    #[Url] public string $sort = 'name';

    #[Url] public string $direction = 'asc';

    public ?string $expanded = null;

    public string $tab = 'providers';

    /**
     * Click a header to sort; click the same header again to reverse it. A NEW column always starts
     * ascending — inheriting the previous column's direction is the classic way a table appears to
     * sort wrongly on first click.
     */
    public function sortBy(string $column): void
    {
        if (! in_array($column, ControlCenterReadModel::SORTABLE, true)) {
            return;
        }

        [$this->sort, $this->direction] = $column === $this->sort
            ? [$column, $this->direction === 'asc' ? 'desc' : 'asc']
            : [$column, 'asc'];
    }

    // ── Slice B · the write pipeline ───────────────────────────────────────────────────────────
    // A proposal is held in component state UNAPPLIED. Nothing is written until confirm() runs, so
    // an operator can compute the consequences of a change and then walk away from it freely.

    /** @var array<string, mixed>|null the current proposal, serialised for the Livewire payload */
    public ?array $proposal = null;

    /** Typed scope name, required only when a change destroys something unrecoverable. */
    public string $confirmName = '';

    /** Explicit acknowledgement, required only when a change breaches the volume budget. */
    public bool $acknowledgeBudget = false;

    public string $changeReason = '';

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

    /**
     * Step 1–2 of the write pipeline: propose and estimate. Writes NOTHING — it computes what would
     * happen and hands it back for the operator to look at. This is the whole difference between a
     * control plane and a form.
     */
    public function proposeToggle(string $scopeType, int $scopeId, string $factType, bool $enable, CollectionPolicyWriter $writer): void
    {
        $set = $writer->propose($scopeType, $scopeId, [
            $factType => ['is_active' => $enable],
        ]);

        $this->proposal = $set->isEmpty() ? null : $this->serialise($set);
        $this->confirmName = '';
        $this->acknowledgeBudget = false;
        $this->changeReason = '';
    }

    public function proposeCadence(string $scopeType, int $scopeId, string $factType, int $cadence, CollectionPolicyWriter $writer): void
    {
        $set = $writer->propose($scopeType, $scopeId, [
            $factType => ['cadence_seconds' => max(1, $cadence)],
        ]);

        $this->proposal = $set->isEmpty() ? null : $this->serialise($set);
        $this->confirmName = '';
        $this->acknowledgeBudget = false;
    }

    public function discardProposal(): void
    {
        $this->reset(['proposal', 'confirmName', 'acknowledgeBudget', 'changeReason']);
    }

    /**
     * Steps 4–6: confirm, audit, apply. The proposal is RE-COMPUTED from current state rather than
     * trusted from the payload — the world may have moved since it was rendered, and a stale
     * estimate is exactly what an operator must not be allowed to act on.
     */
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

    /** Restores a previous state as a new audited change; the trail is append-only. */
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
        // `desired` is kept so confirm() can recompute rather than replay a stale estimate.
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

    public function render(ControlCenterReadModel $readModel, StorageEstimator $estimator)
    {
        $rows = $readModel->rows($this->grain, [
            'search' => $this->search,
            'venue' => $this->venue,
            'kind' => $this->kind,
        ], $this->sort, $this->direction);

        return view('livewire.admin.market-data-control-center', [
            'rows' => $rows,
            'markets' => $readModel->marketUniverseRows(),
            'venues' => DB::table('exchanges')->orderBy('code')->pluck('code'),
            'kinds' => DB::table('products')->distinct()->orderBy('kind')->pluck('kind'),
            'platform' => $estimator->platformTotal(),
            'budgetRows' => (int) config('marketdata.control_center.daily_row_budget', 12_000_000),
            'detail' => $this->expanded !== null ? $this->detailFor($this->expanded) : null,
            'auditTrail' => DB::table('policy_changes as c')
                ->leftJoin('users as u', 'u.id', '=', 'c.applied_by')
                ->orderByDesc('c.applied_at')->limit(10)
                ->get(['c.id', 'c.summary', 'c.rows_before', 'c.rows_after', 'c.applied_at',
                    'c.reverted_at', 'c.reason', 'u.name as operator']),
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
