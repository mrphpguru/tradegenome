{{-- Market Onboard · docs/api-work/MARKET_ONBOARD_PAGE.md --}}
@php
    use App\Domain\MarketData\MarketServices\StorageEstimator;
    $budgetPct = $budgetRows > 0 ? min(100, round($platform['rows'] / $budgetRows * 100)) : 0;
@endphp

<div class="space-y-6">

    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <p class="text-xs uppercase tracking-wide text-slate-500">System · Super admin</p>
            <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900">Market Data</h1>
            <p class="text-sm text-slate-500">
                Search a stock, index, or commodity, choose what to collect, and confirm. Stop anytime — history stays.
            </p>
        </div>
        <div class="min-w-[240px]">
            <div class="flex items-baseline justify-between text-xs">
                <span class="uppercase tracking-wide text-slate-500">Projected daily volume</span>
                <span class="font-medium tabular-nums text-slate-900">
                    {{ StorageEstimator::humanRows($platform['rows']) }} / {{ StorageEstimator::humanRows($budgetRows) }}
                </span>
            </div>
            <div class="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-slate-100">
                <div @class([
                    'h-full rounded-full transition-all',
                    'bg-emerald-500' => $budgetPct < 60,
                    'bg-amber-500' => $budgetPct >= 60 && $budgetPct < 85,
                    'bg-rose-500' => $budgetPct >= 85,
                ]) style="width: {{ max($budgetPct, 1) }}%"></div>
            </div>
        </div>
    </div>

    @if (session('status'))
        <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">
            {{ session('status') }}
        </div>
    @endif

    <livewire:admin.market-onboard-wizard wire:key="market-onboard-wizard" />

    {{-- Currently collecting --}}
    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white" wire:key="collecting-table">
        <div class="flex flex-wrap items-end justify-between gap-3 border-b border-slate-100 px-5 py-3">
            <div>
                <h2 class="text-sm font-semibold text-slate-900">Currently collecting</h2>
                <p class="text-xs text-slate-500">Stop pauses new data only — nothing is deleted.</p>
            </div>
            <div class="relative min-w-[220px] flex-1 sm:max-w-xs">
                <svg class="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400"
                     fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24" aria-hidden="true">
                    <circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" stroke-linecap="round" />
                </svg>
                <input type="search"
                       wire:model.live.debounce.250ms="collectingSearch"
                       placeholder="Search instrument, package, venue…"
                       class="w-full rounded-lg border-slate-200 bg-white py-1.5 pl-8 pr-8 text-xs placeholder:text-slate-400 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30" />
                @if ($collectingSearch !== '')
                    <button type="button" wire:click="clearCollectingSearch"
                            class="absolute right-2 top-1/2 -translate-y-1/2 rounded p-0.5 text-slate-400 hover:text-slate-700"
                            aria-label="Clear search">
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path d="M18 6 6 18M6 6l12 12" stroke-linecap="round" />
                        </svg>
                    </button>
                @endif
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full text-left text-sm">
                <thead class="bg-slate-50/60 text-xs uppercase tracking-wider text-slate-500">
                    <tr>
                        @foreach ([
                            'name' => 'Instrument',
                            'market_type' => 'Type',
                            'packages' => 'Packages',
                            'status' => 'Status',
                        ] as $column => $label)
                            <th class="{{ $column === 'name' ? 'px-5' : 'px-3' }} py-2.5 font-semibold">
                                <button type="button" wire:click="sortCollectingBy('{{ $column }}')"
                                        class="inline-flex items-center gap-1 transition hover:text-slate-800">
                                    {{ $label }}
                                    @if ($collectingSort === $column)
                                        <span class="text-[10px] text-primary-600" aria-hidden="true">
                                            {{ $collectingDirection === 'asc' ? '↑' : '↓' }}
                                        </span>
                                    @endif
                                </button>
                            </th>
                        @endforeach
                        <th class="px-5 py-2.5 text-right font-semibold">Action</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($collectingRows as $row)
                        <tr class="align-top hover:bg-slate-50/60" wire:key="inst-{{ $row['key'] }}">
                            <td class="px-5 py-3">
                                <div class="font-medium text-slate-900">{{ $row['name'] }}</div>
                                <div class="text-[11px] text-slate-400">
                                    <span class="font-mono">{{ $row['symbol'] }}</span>@if($row['venue']) · {{ $row['venue'] }}@endif
                                </div>
                            </td>
                            <td class="px-3 py-3 text-slate-500">{{ $row['market_type'] }}</td>
                            <td class="px-3 py-3">
                                <ul class="space-y-1.5">
                                    @foreach ($row['packages'] as $pkg)
                                        <li class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5"
                                            wire:key="pkg-{{ $pkg['policy_id'] }}">
                                            <span @class([
                                                'h-1.5 w-1.5 shrink-0 translate-y-[-1px] rounded-full',
                                                'bg-emerald-500' => $pkg['on'],
                                                'bg-slate-300' => ! $pkg['on'],
                                            ])></span>
                                            <span @class([
                                                'text-slate-700' => $pkg['on'],
                                                'text-slate-400 line-through' => ! $pkg['on'],
                                            ])>{{ $pkg['package'] }}</span>
                                            <span class="text-[11px] text-slate-400">
                                                {{ $pkg['fact'] }}@if($pkg['detail']) · {{ $pkg['detail'] }}@endif
                                            </span>
                                            @if ($pkg['on'])
                                                <button type="button" wire:click="stopPackage({{ $pkg['policy_id'] }})"
                                                        wire:confirm="Stop collecting? History will be kept."
                                                        class="text-[11px] font-medium text-rose-600 hover:underline">Stop</button>
                                            @else
                                                <button type="button" wire:click="resumePackage({{ $pkg['policy_id'] }})"
                                                        class="text-[11px] font-medium text-primary-600 hover:underline">Resume</button>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </td>
                            <td class="px-3 py-3">
                                @if ($row['status'] === 'ON')
                                    <span class="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-700">
                                        <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>ON
                                    </span>
                                @elseif ($row['status'] === 'Partly on')
                                    <span class="inline-flex items-center gap-1.5 rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700">
                                        <span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span>{{ $row['on_count'] }}/{{ $row['total'] }} on
                                    </span>
                                @else
                                    <span class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-xs font-medium text-slate-500">
                                        <span class="h-1.5 w-1.5 rounded-full bg-slate-300"></span>OFF
                                    </span>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-right">
                                <button type="button"
                                        wire:click="editInstrument(@js($row['symbol']), @js($row['venue']))"
                                        class="text-xs font-medium text-primary-600 hover:underline">Edit</button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-5 py-10 text-center text-sm text-slate-500">
                                @if ($collectingSearch !== '')
                                    Nothing matches “{{ $collectingSearch }}”.
                                    <button type="button" wire:click="clearCollectingSearch"
                                            class="ml-1 font-medium text-primary-600 hover:underline">Clear search</button>
                                @else
                                    Nothing collecting yet. Search above to onboard ACC, Nifty IT, CRUDEOIL, …
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($collectingSearch !== '' && count($collectingRows) > 0)
            <div class="border-t border-slate-100 px-5 py-2 text-[11px] text-slate-400">
                {{ count($collectingRows) }} {{ \Illuminate\Support\Str::plural('instrument', count($collectingRows)) }}
            </div>
        @endif
    </div>

    @if ($auditTrail->isNotEmpty())
        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
            <div class="border-b border-slate-100 px-5 py-2.5 text-xs font-medium uppercase tracking-wide text-slate-500">Recent changes</div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($auditTrail as $change)
                    <li class="px-5 py-2.5 {{ $change->reverted_at ? 'opacity-50' : '' }}">
                        <div class="text-slate-900">{{ $change->summary }}</div>
                        <div class="text-[11px] text-slate-400">{{ $change->operator ?? 'system' }} · {{ \Carbon\CarbonImmutable::parse($change->applied_at)->diffForHumans(short: true) }}</div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="rounded-xl border border-dashed border-slate-300 px-5 py-3">
        <button type="button" wire:click="$toggle('showAdvanced')" class="text-xs font-medium text-slate-600 underline hover:text-slate-900">
            {{ $showAdvanced ? 'Hide advanced' : 'Show advanced (option universe seed, Asset/Product/Instrument browser)' }}
        </button>
    </div>

    @if ($showAdvanced)
        @include('livewire.admin.partials.market-data-control-center-advanced')
    @endif
</div>
