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
                <p class="text-[11px] text-gray-500 dark:text-gray-400">Slice A · observe — configuration and health, read-only</p>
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

    <div class="grid gap-4 lg:grid-cols-[220px_1fr]">

        {{-- Facet rail --}}
        <aside class="space-y-4 rounded-xl border border-gray-200 bg-white p-4 lg:sticky lg:top-4 lg:self-start dark:border-gray-800 dark:bg-gray-900">
            <div>
                <label class="text-[10px] font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Grain</label>
                <div class="mt-1.5 flex rounded-lg border border-gray-200 p-0.5 dark:border-gray-700">
                    @foreach (['asset' => 'Asset', 'product' => 'Product', 'instrument' => 'Instrument'] as $value => $label)
                        <button type="button" wire:click="setGrain('{{ $value }}')" @class([
                            'flex-1 rounded-md px-2 py-1 text-[11px] font-medium transition',
                            'bg-gray-900 text-white dark:bg-gray-100 dark:text-gray-900' => $grain === $value,
                            'text-gray-600 hover:bg-gray-50 dark:text-gray-400 dark:hover:bg-gray-800' => $grain !== $value,
                        ])>{{ $label }}</button>
                    @endforeach
                </div>
                @if ($grain === 'product')
                    <p class="mt-1.5 text-[10px] leading-snug text-gray-400 dark:text-gray-500">
                        Collection policy is written at product level — one row covers every contract in the series.
                    </p>
                @endif
            </div>

            <div>
                <label class="text-[10px] font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Venue</label>
                <select wire:model.live="venue" class="mt-1.5 w-full rounded-lg border-gray-200 text-[12px] dark:border-gray-700 dark:bg-gray-800">
                    <option value="">All venues</option>
                    @foreach ($venues as $code)<option value="{{ $code }}">{{ $code }}</option>@endforeach
                </select>
            </div>

            <div>
                <label class="text-[10px] font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Kind</label>
                <select wire:model.live="kind" class="mt-1.5 w-full rounded-lg border-gray-200 text-[12px] dark:border-gray-700 dark:bg-gray-800">
                    <option value="">All kinds</option>
                    @foreach ($kinds as $value)<option value="{{ $value }}">{{ $value }}</option>@endforeach
                </select>
            </div>

            @if ($search !== '' || $venue !== '' || $kind !== '')
                <button type="button" wire:click="clearFilters" class="text-[11px] text-gray-500 underline hover:text-gray-900 dark:hover:text-gray-200">Clear filters</button>
            @endif

            <div class="border-t border-gray-100 pt-3 dark:border-gray-800">
                <div class="text-[10px] font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Legend</div>
                <dl class="mt-2 space-y-1.5 text-[11px] text-gray-500 dark:text-gray-400">
                    <div class="flex items-center gap-2"><span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span> arriving now</div>
                    <div class="flex items-center gap-2"><span class="h-1.5 w-1.5 rounded-full bg-amber-500"></span> configured, stale</div>
                    <div class="flex items-center gap-2"><span class="h-1.5 w-1.5 rounded-full bg-gray-300 dark:bg-gray-600"></span> never collected</div>
                    <div class="flex items-center gap-2"><span class="text-amber-600 dark:text-amber-500">⚠</span> loss is permanent</div>
                </dl>
            </div>
        </aside>

        {{-- Entity table --}}
        <section class="min-w-0 space-y-3">
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="Search asset, product, instrument or token…"
                   class="w-full rounded-lg border-gray-200 text-[13px] dark:border-gray-700 dark:bg-gray-900" />

            <div class="overflow-hidden rounded-xl border border-gray-200 bg-white dark:border-gray-800 dark:bg-gray-900">
                <table class="w-full text-left text-[12px]">
                    <thead class="border-b border-gray-200 bg-gray-50 text-[10px] uppercase tracking-wide text-gray-500 dark:border-gray-800 dark:bg-gray-800/50 dark:text-gray-400">
                        <tr>
                            <th class="px-4 py-2 font-medium">Entity</th>
                            <th class="px-3 py-2 font-medium">Kind</th>
                            <th class="px-3 py-2 font-medium">Venue</th>
                            <th class="px-3 py-2 font-medium">Health</th>
                            <th class="px-3 py-2 font-medium">Providers</th>
                            <th class="px-3 py-2 font-medium">Facts</th>
                            <th class="px-3 py-2 text-right font-medium">Rows/day</th>
                            <th class="px-4 py-2 text-right font-medium">Storage/day</th>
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
                {{ $rows->count() }} {{ Str::plural($grain, $rows->count()) }} ·
                volume is projected from live policy, never stored — it recomputes as configuration changes.
            </p>
        </section>
    </div>
</div>
