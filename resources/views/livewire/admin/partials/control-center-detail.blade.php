{{-- Expanded entity detail. Tabs, not a modal — the list must stay visible for comparison. --}}
<div class="space-y-3">

    {{-- Segmented control rather than underlined text: underlines read as links, and these are
         exclusive views of one entity. Matches the grain switch in the toolbar, so the same
         interaction looks the same everywhere on the page. --}}
    <div class="flex items-center justify-between gap-3">
        <div class="inline-flex rounded-lg bg-gray-100 p-0.5 dark:bg-gray-800" role="tablist">
            @foreach (['providers' => 'Providers', 'collection' => 'Collection', 'health' => 'Health', 'contracts' => 'Contracts'] as $value => $label)
                <button type="button" wire:click="setTab('{{ $value }}')" role="tab"
                        aria-selected="{{ $tab === $value ? 'true' : 'false' }}"
                        @class([
                            'rounded-md px-3 py-1 text-[11px] font-medium transition',
                            'bg-white text-gray-900 shadow-sm dark:bg-gray-900 dark:text-gray-100' => $tab === $value,
                            'text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-gray-200' => $tab !== $value,
                        ])>{{ $label }}</button>
            @endforeach
        </div>

        <div class="truncate text-[10px] uppercase tracking-wide text-gray-400 dark:text-gray-500">
            {{ $row->reference }} · {{ $row->name }}
        </div>
    </div>

    @if ($tab === 'providers')
        {{-- Identity and reachability only. Priority is per FACT TYPE and lives in Collection. --}}
        <table class="w-full text-left text-[11px]">
            <thead class="text-[10px] uppercase tracking-wide text-gray-400 dark:text-gray-500">
                <tr>
                    <th class="py-1.5 pr-4 font-medium">Provider</th>
                    <th class="py-1.5 pr-4 font-medium">Coverage</th>
                    <th class="py-1.5 pr-4 font-medium">State</th>
                    <th class="py-1.5 pr-4 font-medium">Last verified</th>
                    <th class="py-1.5 font-medium">Serves</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($detail['providers'] as $provider)
                    @php
                        $serves = collect($detail['capabilities'])
                            ->where('provider', $provider['provider'])->where('is_supported', 1)
                            ->pluck('fact_type');
                    @endphp
                    <tr>
                        <td class="py-2 pr-4 font-medium uppercase text-gray-900 dark:text-gray-100">{{ $provider['provider'] }}</td>
                        <td class="py-2 pr-4 tabular-nums text-gray-600 dark:text-gray-400">
                            {{ $provider['mapped'] }} / {{ $provider['total'] }}
                        </td>
                        <td class="py-2 pr-4">
                            <span @class([
                                'rounded px-1.5 py-0.5 text-[10px] font-medium',
                                'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-400' => $provider['state'] === 'enabled',
                                'bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-400' => $provider['state'] === 'partial',
                                'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400' => in_array($provider['state'], ['unmapped', 'disabled'], true),
                            ])>{{ $provider['state'] }}</span>
                        </td>
                        <td class="py-2 pr-4 text-gray-500 dark:text-gray-400">
                            {{ $provider['last_verified_at'] ? \Carbon\CarbonImmutable::parse($provider['last_verified_at'])->diffForHumans(short: true) : '—' }}
                        </td>
                        <td class="py-2 text-gray-500 dark:text-gray-400">
                            {{ $serves->isEmpty() ? '—' : $serves->map(fn ($f) => str_replace('_', ' ', $f))->implode(' · ') }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="text-[10px] text-gray-400 dark:text-gray-500">
            <strong>unmapped</strong> means the provider does not list this instrument — a market fact, not a failure.
            Priority is configured per fact type, not here, because a provider can be first for quotes and unusable for bars.
        </p>

    @elseif ($tab === 'collection')
        @if ($detail['policies']->isEmpty())
            <p class="py-4 text-[11px] text-gray-400 dark:text-gray-500">
                No collection policy — nothing is being collected for this entity.
            </p>
        @else
            <table class="w-full text-left text-[11px]">
                <thead class="text-[10px] uppercase tracking-wide text-gray-400 dark:text-gray-500">
                    <tr>
                        <th class="py-1.5 pr-4 font-medium">Fact</th>
                        <th class="py-1.5 pr-4 font-medium">State</th>
                        <th class="py-1.5 pr-4 font-medium">Granularity</th>
                        <th class="py-1.5 pr-4 font-medium">Cadence</th>
                        <th class="py-1.5 pr-4 font-medium">History</th>
                        <th class="py-1.5 font-medium">Provider priority</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                    @foreach ($detail['policies'] as $policy)
                        <tr>
                            <td class="py-2 pr-4 font-medium text-gray-900 dark:text-gray-100">
                                {{ str_replace('_', ' ', $policy->fact_type) }}
                                @if ($policy->is_prospective_only)
                                    <span title="Loss is permanent — this fact cannot be re-acquired" class="text-amber-600 dark:text-amber-500">⚠</span>
                                @endif
                            </td>
                            <td class="py-2 pr-4">
                                {{-- Slice B: the toggle PROPOSES, it does not write. Nothing changes
                                     until the impact panel is confirmed. --}}
                                <button type="button"
                                        wire:click="proposeToggle('{{ $detail['grain'] }}', {{ $detail['id'] }}, '{{ $policy->fact_type }}', {{ $policy->is_active ? 'false' : 'true' }})"
                                        @class([
                                            'rounded px-1.5 py-0.5 text-[10px] font-medium transition hover:ring-1 hover:ring-gray-400',
                                            'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-400' => $policy->is_active,
                                            'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400' => ! $policy->is_active,
                                        ])>{{ $policy->is_active ? 'collecting' : 'off' }}</button>
                            </td>
                            <td class="py-2 pr-4 text-gray-600 dark:text-gray-400">{{ $policy->granularity ?: '—' }}</td>
                            <td class="py-2 pr-4 tabular-nums text-gray-600 dark:text-gray-400">{{ $policy->cadence_seconds ? $policy->cadence_seconds.'s' : '—' }}</td>
                            <td class="py-2 pr-4 tabular-nums text-gray-600 dark:text-gray-400">{{ $policy->history_depth_days ? $policy->history_depth_days.'d' : 'forward only' }}</td>
                            <td class="py-2 text-gray-600 dark:text-gray-400">
                                @foreach (json_decode($policy->provider_precedence, true) ?? [] as $i => $provider)
                                    <span class="mr-1 tabular-nums text-gray-400 dark:text-gray-500">{{ $i + 1 }}</span><span class="mr-2 uppercase">{{ $provider }}</span>
                                @endforeach
                            </td>
                        </tr>
                    @endforeach

                    {{-- Greeks are DERIVED per the frozen domain model — information, not a control. --}}
                    <tr class="opacity-50">
                        <td class="py-2 pr-4 font-medium text-gray-900 dark:text-gray-100">greeks</td>
                        <td class="py-2 pr-4"><span class="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-medium text-gray-500 dark:bg-gray-800 dark:text-gray-400">derived</span></td>
                        <td class="py-2 pr-4 text-gray-500 dark:text-gray-400" colspan="4">
                            computed on read from option quotes — never stored, so a re-tuned model cannot rewrite history
                        </td>
                    </tr>
                </tbody>
            </table>
            <p class="text-[10px] text-gray-400 dark:text-gray-500">
                ⚠ marks prospective-only facts: intraday open interest and depth have no historical source anywhere,
                so a session not collected is permanently lost — unlike bars, which can be backfilled.
            </p>
        @endif

    @elseif ($tab === 'health')
        <div class="grid gap-4 sm:grid-cols-2">
            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="text-[10px] uppercase tracking-wide text-gray-400 dark:text-gray-500">Arriving</div>
                @if ($row->health)
                    <div class="mt-1 flex items-center gap-2">
                        <span class="h-2 w-2 rounded-full {{ $row->health->dotClass() }}"></span>
                        <span class="text-[13px] font-medium text-gray-900 dark:text-gray-100">{{ $row->health->label() }}</span>
                    </div>
                    <dl class="mt-2 space-y-1 text-[11px] text-gray-500 dark:text-gray-400">
                        <div>Last bar · {{ $row->health->lastBarAt?->diffForHumans(short: true) ?? 'never' }}</div>
                        <div>Last quote · {{ $row->health->lastQuoteAt?->diffForHumans(short: true) ?? 'never' }}</div>
                    </dl>
                @else
                    <p class="mt-1 text-[11px] text-gray-400 dark:text-gray-500">Not tracked at this grain.</p>
                @endif
            </div>

            <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <div class="text-[10px] uppercase tracking-wide text-gray-400 dark:text-gray-500">Projected volume</div>
                <div class="mt-1 text-[13px] font-medium tabular-nums text-gray-900 dark:text-gray-100">
                    {{ $row->rowsLabel() }} rows/day · {{ $row->storageLabel() }}/day
                </div>
                <p class="mt-2 text-[11px] text-gray-500 dark:text-gray-400">
                    Across {{ $row->instrumentCount }} contracts. Derived from live policy — never stored, so it cannot go stale.
                </p>
            </div>
        </div>

    @else
        <table class="w-full text-left text-[11px]">
            <thead class="text-[10px] uppercase tracking-wide text-gray-400 dark:text-gray-500">
                <tr>
                    <th class="py-1.5 pr-4 font-medium">Contract</th>
                    <th class="py-1.5 pr-4 font-medium">Expiry</th>
                    <th class="py-1.5 font-medium">State</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($detail['instruments'] as $instrument)
                    <tr>
                        <td class="py-1.5 pr-4 font-mono text-gray-700 dark:text-gray-300">{{ $instrument->canonical_key }}</td>
                        <td class="py-1.5 pr-4 tabular-nums text-gray-600 dark:text-gray-400">{{ $instrument->expiry_date ?? '—' }}</td>
                        <td class="py-1.5 text-gray-500 dark:text-gray-400">{{ $instrument->is_active ? 'active' : 'inactive' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
