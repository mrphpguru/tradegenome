{{-- Market Data Control Center · Slice A (observe). Read-only: no control renders here yet. --}}
@php
    use App\Domain\MarketData\MarketServices\StorageEstimator;
    $budgetPct = $budgetRows > 0 ? min(100, round($platform['rows'] / $budgetRows * 100)) : 0;
@endphp

<div class="space-y-4">

    {{-- Platform bar — the budget meter is a guardrail rendered continuously, not decoration. --}}
    <div class="rounded-xl border border-gray-200 bg-white px-5 py-4 dark:border-gray-800 dark:bg-gray-900">
        <div class="flex flex-wrap items-center gap-x-8 gap-y-3">
            <div>
                <h1 class="text-lg font-semibold tracking-tight text-gray-900 dark:text-gray-100">Market Data Control Center</h1>
                <p class="text-[11px] text-gray-500 dark:text-gray-400">Selective universe · collection_policies is the runtime master switch</p>
            </div>

            <div class="hidden h-9 w-px bg-gray-200 lg:block dark:bg-gray-800"></div>

            <div class="min-w-[220px] flex-1">
                <div class="flex items-baseline justify-between text-[11px]">
                    <span class="uppercase tracking-wide text-gray-500 dark:text-gray-400">Projected daily volume</span>
                    <span class="tabular-nums font-medium text-gray-900 dark:text-gray-100">
                        {{ StorageEstimator::humanRows($platform['rows']) }} / {{ StorageEstimator::humanRows($budgetRows) }}
                    </span>
                </div>
                <div class="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                    <div @class([
                        'h-full rounded-full transition-all',
                        'bg-emerald-500' => $budgetPct < 60,
                        'bg-amber-500' => $budgetPct >= 60 && $budgetPct < 85,
                        'bg-rose-500' => $budgetPct >= 85,
                    ]) style="width: {{ max($budgetPct, 1) }}%"></div>
                </div>
                <div class="mt-1 text-[11px] text-gray-400 dark:text-gray-500">
                    {{ StorageEstimator::humanBytes($platform['bytes']) }}/day · {{ $budgetPct }}% of budget
                </div>
            </div>

            <div class="grid grid-cols-2 gap-x-6 gap-y-1 text-[11px] sm:grid-cols-4">
                @foreach ($platform['by_fact'] as $factType => $factRows)
                    <div>
                        <div class="uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ str_replace('_', ' ', $factType) }}</div>
                        <div class="tabular-nums font-medium text-gray-900 dark:text-gray-100">{{ StorageEstimator::humanRows($factRows) }}</div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-[12px] text-emerald-800 dark:border-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-300">
            {{ session('status') }}
        </div>
    @endif

    {{-- Market Universe switchboard — collection_policies is the master switch. --}}
    <div class="rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 px-5 py-3 dark:border-gray-800">
            <div>
                <h2 class="text-[13px] font-semibold text-gray-900 dark:text-gray-100">Market Universe</h2>
                <p class="text-[11px] text-gray-500 dark:text-gray-400">
                    Explicit onboard only. OFF stops collection — identities and history stay. Catalogue-only names (e.g. DABUR) never appear here.
                </p>
            </div>
            <button type="button" wire:click="seedUniverseFromConfig"
                    class="rounded-md border border-gray-300 px-3 py-1.5 text-[11px] font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-800"
                    wire:confirm="Seed/refresh option_chain policies from config underlyings? Scheduled sessions stay ON; others (e.g. single-stock) stay OFF.">
                Seed from capture config
            </button>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-left text-[12px]">
                <thead class="bg-gray-50 text-[10px] uppercase tracking-wide text-gray-500 dark:bg-gray-800/60 dark:text-gray-400">
                    <tr>
                        <th class="px-5 py-2 font-medium">Market</th>
                        <th class="px-3 py-2 font-medium">Venue</th>
                        <th class="px-3 py-2 font-medium">Product</th>
                        <th class="px-3 py-2 font-medium">Collecting</th>
                        <th class="px-3 py-2 font-medium">Providers</th>
                        <th class="px-5 py-2 font-medium text-right">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @forelse ($markets as $m)
                        @php
                            $sel = is_string($m->selector) ? json_decode($m->selector, true) : (array) $m->selector;
                            $sessionKey = $sel['capture']['session'] ?? '—';
                            $precedence = is_string($m->provider_precedence)
                                ? implode(' → ', json_decode($m->provider_precedence, true) ?: [])
                                : '';
                            $on = (bool) $m->is_active && (bool) $m->live_enabled;
                        @endphp
                        <tr wire:key="market-{{ $m->asset_id }}-{{ $m->product_id }}">
                            <td class="px-5 py-2.5">
                                <div class="font-medium text-gray-900 dark:text-gray-100">{{ $m->symbol }}</div>
                                <div class="text-[10px] text-gray-500">{{ $m->asset_class }} · session {{ $sessionKey }}</div>
                            </td>
                            <td class="px-3 py-2.5 text-gray-600 dark:text-gray-300">{{ $m->venue ?? '—' }}</td>
                            <td class="px-3 py-2.5 font-mono text-[11px] text-gray-600 dark:text-gray-300">{{ $m->product_code }}</td>
                            <td class="px-3 py-2.5">
                                @if ($on)
                                    <span class="rounded bg-emerald-50 px-1.5 py-0.5 text-[10px] font-medium text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300">ON</span>
                                @else
                                    <span class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-400">OFF</span>
                                @endif
                            </td>
                            <td class="px-3 py-2.5 text-[11px] text-gray-500">{{ $precedence }}</td>
                            <td class="px-5 py-2.5 text-right">
                                @if ($on)
                                    <button type="button" wire:click="toggleMarket({{ $m->asset_id }}, false)"
                                            class="text-[11px] font-medium text-rose-600 hover:underline dark:text-rose-400"
                                            wire:confirm="Stop collecting {{ $m->symbol }}? Historical data and identities will be kept.">
                                        Turn OFF
                                    </button>
                                @else
                                    <button type="button" wire:click="toggleMarket({{ $m->asset_id }}, true)"
                                            class="text-[11px] font-medium text-emerald-700 hover:underline dark:text-emerald-400">
                                        Turn ON
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-5 py-6 text-center text-[12px] text-gray-500">
                                No option markets onboarded yet. Click <strong>Seed from capture config</strong> to create policies for the configured watch list (stocks stay OFF unless their session is scheduled).
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{-- IMPACT PREVIEW — steps 2–4 of the write pipeline. A proposal is computed and shown here,
         unapplied; it can be discarded freely. Nothing has been written at this point. --}}
    @if ($proposal)
        <div class="rounded-xl border-2 border-gray-900 bg-white p-5 dark:border-gray-100 dark:bg-gray-900">
            <div class="flex items-start justify-between gap-4">
                <div>
                    <div class="text-[10px] font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Impact preview — not yet applied</div>
                    <h2 class="mt-0.5 text-[15px] font-semibold text-gray-900 dark:text-gray-100">{{ $proposal['summary'] }}</h2>
                </div>
                <button type="button" wire:click="discardProposal" class="text-[11px] text-gray-500 underline hover:text-gray-900 dark:hover:text-gray-200">Discard</button>
            </div>

            <dl class="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-4">
                <div>
                    <dt class="text-[10px] uppercase tracking-wide text-gray-500 dark:text-gray-400">Rows/day</dt>
                    <dd class="mt-0.5 text-[15px] font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $proposal['rows_delta_label'] }}</dd>
                </div>
                <div>
                    <dt class="text-[10px] uppercase tracking-wide text-gray-500 dark:text-gray-400">Storage/day</dt>
                    <dd class="mt-0.5 text-[15px] font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ $proposal['bytes_delta_label'] }}</dd>
                </div>
                <div>
                    <dt class="text-[10px] uppercase tracking-wide text-gray-500 dark:text-gray-400">Change</dt>
                    <dd class="mt-0.5 text-[15px] font-semibold tabular-nums text-gray-900 dark:text-gray-100">
                        {{ $proposal['percent_delta'] === null ? 'new' : ($proposal['percent_delta'] > 0 ? '+' : '').$proposal['percent_delta'].'%' }}
                    </dd>
                </div>
                <div>
                    <dt class="text-[10px] uppercase tracking-wide text-gray-500 dark:text-gray-400">Policies</dt>
                    <dd class="mt-0.5 text-[15px] font-semibold tabular-nums text-gray-900 dark:text-gray-100">{{ count($proposal['changes']) }}</dd>
                </div>
            </dl>

            @foreach ($proposal['warnings'] as $warning)
                <div class="mt-3 rounded-lg border px-3 py-2 text-[11px] {{ $warning['tone'] }}">
                    <div class="font-semibold">{{ $warning['title'] }}</div>
                    <div class="mt-0.5 leading-snug">{{ $warning['detail'] }}</div>
                </div>
            @endforeach

            <div class="mt-4 space-y-3 border-t border-gray-100 pt-4 dark:border-gray-800">
                @if ($proposal['requires_typed'])
                    <div>
                        <label class="text-[11px] font-medium text-gray-700 dark:text-gray-300">
                            Type <span class="font-mono text-gray-900 dark:text-gray-100">{{ $proposal['scope_label'] }}</span> to confirm permanent loss
                        </label>
                        <input type="text" wire:model="confirmName" class="mt-1 w-full max-w-sm rounded-lg border-gray-300 text-[12px] dark:border-gray-700 dark:bg-gray-800" />
                        @error('confirmName') <p class="mt-1 text-[11px] text-rose-600">{{ $message }}</p> @enderror
                    </div>
                @endif

                @if ($proposal['requires_budget'])
                    <label class="flex items-start gap-2 text-[11px] text-gray-700 dark:text-gray-300">
                        <input type="checkbox" wire:model="acknowledgeBudget" class="mt-0.5 rounded border-gray-300 dark:border-gray-600" />
                        <span>I accept that this exceeds the platform's daily volume budget.</span>
                    </label>
                    @error('acknowledgeBudget') <p class="text-[11px] text-rose-600">{{ $message }}</p> @enderror
                @endif

                <input type="text" wire:model="changeReason" placeholder="Reason (optional, recorded in the audit trail)"
                       class="w-full max-w-lg rounded-lg border-gray-300 text-[12px] dark:border-gray-700 dark:bg-gray-800" />

                @error('proposal') <p class="text-[11px] text-rose-600">{{ $message }}</p> @enderror

                <div class="flex items-center gap-2">
                    <button type="button" wire:click="confirm" @disabled($proposal['blocked'])
                            class="rounded-lg bg-gray-900 px-4 py-1.5 text-[12px] font-medium text-white disabled:opacity-40 dark:bg-gray-100 dark:text-gray-900">
                        {{ $proposal['blocked'] ? 'Cannot apply' : 'Apply' }}
                    </button>
                    <button type="button" wire:click="discardProposal" class="rounded-lg border border-gray-300 px-4 py-1.5 text-[12px] text-gray-700 dark:border-gray-700 dark:text-gray-300">Cancel</button>
                </div>
            </div>
        </div>
    @endif

    {{-- Single toolbar. The filter rail was a permanent 220px column serving three controls; folding
         it into one row returns that width to the table, which is what an operator actually scans. --}}
    <div class="flex flex-wrap items-center gap-2 rounded-xl border border-gray-200 bg-white p-2 dark:border-gray-800 dark:bg-gray-900">

        <div class="relative min-w-[240px] flex-1">
            <svg class="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-width="2" d="m21 21-4.35-4.35M17 11a6 6 0 1 1-12 0 6 6 0 0 1 12 0Z"/>
            </svg>
            <input type="search" wire:model.live.debounce.300ms="search"
                   placeholder="Search asset, product, instrument or token…"
                   class="h-8 w-full rounded-lg border-gray-200 pl-8 text-[12px] placeholder:text-gray-400 dark:border-gray-700 dark:bg-gray-800" />
        </div>

        {{-- Segmented control, not tabs: these are mutually exclusive views of the same data. --}}
        <div class="flex rounded-lg bg-gray-100 p-0.5 dark:bg-gray-800" role="group" aria-label="Grain">
            @foreach (['asset' => 'Asset', 'product' => 'Product', 'instrument' => 'Instrument'] as $value => $label)
                <button type="button" wire:click="setGrain('{{ $value }}')"
                        title="{{ $value === 'product' ? 'Collection policy is written at product level' : ucfirst($value).' view' }}"
                        @class([
                            'rounded-md px-2.5 py-1 text-[11px] font-medium transition',
                            'bg-white text-gray-900 shadow-sm dark:bg-gray-900 dark:text-gray-100' => $grain === $value,
                            'text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-gray-200' => $grain !== $value,
                        ])>{{ $label }}</button>
            @endforeach
        </div>

        <select wire:model.live="venue" class="h-8 rounded-lg border-gray-200 py-0 pr-7 text-[11px] dark:border-gray-700 dark:bg-gray-800">
            <option value="">All venues</option>
            @foreach ($venues as $code)<option value="{{ $code }}">{{ $code }}</option>@endforeach
        </select>

        <select wire:model.live="kind" class="h-8 rounded-lg border-gray-200 py-0 pr-7 text-[11px] dark:border-gray-700 dark:bg-gray-800">
            <option value="">All kinds</option>
            @foreach ($kinds as $value)<option value="{{ $value }}">{{ $value }}</option>@endforeach
        </select>

        @if ($search !== '' || $venue !== '' || $kind !== '')
            <button type="button" wire:click="clearFilters" title="Clear filters"
                    class="flex h-8 w-8 items-center justify-center rounded-lg border border-gray-200 text-gray-400 transition hover:text-gray-900 dark:border-gray-700 dark:hover:text-gray-200">
                <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-width="2" d="M6 18 18 6M6 6l12 12"/></svg>
            </button>
        @endif

        <div class="ml-auto flex items-center gap-3 pr-1 text-[11px] text-gray-400 dark:text-gray-500">
            {{-- Legend inline and compact; it was a whole rail section for four lines of key. --}}
            <span class="hidden items-center gap-2.5 xl:flex">
                <span class="flex items-center gap-1" title="Arriving now"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>live</span>
                <span class="flex items-center gap-1" title="Configured but stale"><span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>stale</span>
                <span class="flex items-center gap-1" title="Never collected"><span class="h-1.5 w-1.5 rounded-full bg-gray-300 dark:bg-gray-600"></span>none</span>
                <span title="Loss is permanent — cannot be backfilled" class="text-amber-600 dark:text-amber-500">⚠ permanent</span>
            </span>
            <span class="tabular-nums">{{ $rows->count() }} {{ Str::plural($grain, $rows->count()) }}</span>
        </div>
    </div>

    <div class="grid gap-4">
        <section class="min-w-0 space-y-3">

            <div class="overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
                <table class="w-full text-left text-[12px]">
                    @php
                        // column key => [label, alignment, first-cell padding]
                        $columns = [
                            'name'      => ['Entity',      'text-left',  'px-4'],
                            'kind'      => ['Kind',        'text-left',  'px-3'],
                            'venue'     => ['Venue',       'text-left',  'px-3'],
                            'health'    => ['Health',      'text-left',  'px-3'],
                            'providers' => ['Providers',   'text-left',  'px-3'],
                            'facts'     => ['Facts',       'text-left',  'px-3'],
                            'rows'      => ['Rows/day',    'text-right', 'px-3'],
                            'storage'   => ['Storage/day', 'text-right', 'px-4'],
                        ];
                    @endphp
                    <thead class="border-b border-gray-200 bg-gray-50 text-[10px] uppercase tracking-wide text-gray-500 dark:border-gray-800 dark:bg-gray-800/50 dark:text-gray-400">
                        <tr>
                            @foreach ($columns as $column => [$label, $align, $pad])
                                <th class="{{ $pad }} py-2 font-medium {{ $align }}">
                                    <button type="button" wire:click="sortBy('{{ $column }}')"
                                            class="group inline-flex items-center gap-1 uppercase tracking-wide transition hover:text-gray-900 dark:hover:text-gray-200
                                                   {{ $sort === $column ? 'text-gray-900 dark:text-gray-100' : '' }}
                                                   {{ $align === 'text-right' ? 'flex-row-reverse' : '' }}">
                                        {{ $label }}
                                        @if ($sort === $column)
                                            {{-- Active direction, always shown --}}
                                            <svg class="h-3 w-3 {{ $direction === 'desc' ? 'rotate-180' : '' }}" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-width="2.5" d="m6 15 6-6 6 6"/>
                                            </svg>
                                        @else
                                            {{-- Affordance on hover only, so eight arrows do not compete with the data --}}
                                            <svg class="h-3 w-3 opacity-0 transition group-hover:opacity-40" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-width="2.5" d="m6 15 6-6 6 6"/>
                                            </svg>
                                        @endif
                                    </button>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($rows as $row)
                            @php $key = $row->grain.':'.$row->id; @endphp
                            <tr wire:key="row-{{ $key }}" wire:click="toggle('{{ $key }}')" @class([
                                'cursor-pointer transition hover:bg-gray-50 dark:hover:bg-gray-800/50',
                                'bg-gray-50 dark:bg-gray-800/50' => $expanded === $key,
                            ])>
                                <td class="px-4 py-2.5">
                                    <div class="font-medium text-gray-900 dark:text-gray-100">{{ $row->name }}</div>
                                    <div class="text-[10px] tabular-nums text-gray-400 dark:text-gray-500">
                                        {{ $row->reference }}
                                        @if ($row->grain !== 'instrument') · {{ $row->instrumentCount }} contracts @endif
                                        @if ($row->expiringSoon()) <span class="text-amber-600 dark:text-amber-500">· expires {{ $row->expiresOn->diffForHumans() }}</span> @endif
                                    </div>
                                </td>
                                <td class="px-3 py-2.5 uppercase text-gray-500 dark:text-gray-400">{{ $row->kind }}</td>
                                <td class="px-3 py-2.5 text-gray-500 dark:text-gray-400">{{ $row->venue ?: '—' }}</td>
                                <td class="px-3 py-2.5">
                                    @if ($row->health)
                                        <span class="inline-flex items-center gap-1.5 text-gray-600 dark:text-gray-300">
                                            <span class="h-1.5 w-1.5 rounded-full {{ $row->health->dotClass() }}"></span>
                                            {{ $row->health->freshness() }}
                                        </span>
                                    @else
                                        <span class="text-gray-300 dark:text-gray-600">—</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2.5">
                                    <div class="flex gap-1">
                                        @forelse ($row->providers as $provider)
                                            <span title="{{ $provider->provider }}" @class([
                                                'rounded px-1.5 py-0.5 text-[10px] font-medium uppercase',
                                                'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-400' => ($provider->mapped ?? 0) > 0,
                                                'bg-gray-100 text-gray-400 dark:bg-gray-800 dark:text-gray-500' => ($provider->mapped ?? 0) === 0,
                                            ])>{{ substr($provider->provider, 0, 2) }}</span>
                                        @empty
                                            <span class="text-gray-300 dark:text-gray-600">—</span>
                                        @endforelse
                                    </div>
                                </td>
                                <td class="px-3 py-2.5">
                                    <div class="flex gap-1 font-mono text-[10px]">
                                        @foreach ($row->glyphs() as $glyph)
                                            <span @class([
                                                'rounded px-1 py-0.5',
                                                'bg-gray-900 text-white dark:bg-gray-100 dark:text-gray-900' => $glyph['enabled'],
                                                'bg-gray-100 text-gray-300 dark:bg-gray-800 dark:text-gray-600' => ! $glyph['enabled'],
                                            ])>{{ $glyph['label'] }}</span>
                                        @endforeach
                                    </div>
                                </td>
                                <td class="px-3 py-2.5 text-right tabular-nums text-gray-700 dark:text-gray-300">{{ $row->rowsLabel() }}</td>
                                <td class="px-4 py-2.5 text-right tabular-nums text-gray-700 dark:text-gray-300">{{ $row->storageLabel() }}</td>
                            </tr>

                            @if ($expanded === $key && $detail)
                                <tr wire:key="detail-{{ $key }}" class="bg-gray-50/60 dark:bg-gray-800/30">
                                    <td colspan="8" class="px-4 py-4">
                                        @include('livewire.admin.partials.control-center-detail', ['detail' => $detail, 'row' => $row, 'tab' => $tab])
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr>
                                <td colspan="8" class="px-4 py-10 text-center text-gray-400 dark:text-gray-500">
                                    Nothing matches these filters.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <p class="text-[11px] text-gray-400 dark:text-gray-500">
                Volume is projected from live policy, never stored — it recomputes as configuration changes.
                @if ($grain === 'product') Collection policy is written at product level, so one row covers every contract in the series. @endif
            </p>

            {{-- AUDIT TRAIL — append-only. A revert is a new entry, never a deletion: "who turned
                 this off and when" must survive the turning back on. --}}
            @if ($auditTrail->isNotEmpty())
                <div class="rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
                    <div class="border-b border-gray-100 px-4 py-2 text-[10px] font-medium uppercase tracking-wide text-gray-500 dark:border-gray-800 dark:text-gray-400">
                        Recent changes
                    </div>
                    <table class="w-full text-left text-[11px]">
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($auditTrail as $change)
                                <tr @class(['opacity-50' => $change->reverted_at !== null])>
                                    <td class="px-4 py-2">
                                        <div class="text-gray-900 dark:text-gray-100">{{ $change->summary }}</div>
                                        <div class="text-[10px] text-gray-400 dark:text-gray-500">
                                            {{ $change->operator ?? 'system' }} ·
                                            {{ \Carbon\CarbonImmutable::parse($change->applied_at)->diffForHumans(short: true) }}
                                            @if ($change->reason) · {{ $change->reason }} @endif
                                            @if ($change->reverted_at) · <span class="text-amber-600 dark:text-amber-500">reverted</span> @endif
                                        </div>
                                    </td>
                                    <td class="px-3 py-2 text-right tabular-nums text-gray-500 dark:text-gray-400">
                                        {{ \App\Domain\MarketData\MarketServices\StorageEstimator::humanRows($change->rows_before) }}
                                        →
                                        {{ \App\Domain\MarketData\MarketServices\StorageEstimator::humanRows($change->rows_after) }}
                                    </td>
                                    <td class="px-4 py-2 text-right">
                                        @if ($change->reverted_at === null)
                                            <button type="button" wire:click="revertChange({{ $change->id }})"
                                                    wire:confirm="Restore the previous configuration? This is recorded as a new change."
                                                    class="text-[11px] text-gray-500 underline hover:text-gray-900 dark:hover:text-gray-200">revert</button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>
</div>
