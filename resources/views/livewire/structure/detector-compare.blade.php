<div class="space-y-4">
    <div class="rounded-2xl border border-slate-200 bg-white px-5 py-4 shadow-sm">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-lg font-semibold text-slate-900">Detector Comparison <span class="text-slate-400">· safe evolution</span></h1>
                <p class="text-xs text-slate-500">Bump <code class="rounded bg-slate-100 px-1">params_version</code>, tune, rebuild, then compare. Two versions coexist in the store.</p>
            </div>
            <a href="{{ route('structure.validate') }}" wire:navigate class="text-xs font-medium text-primary-600 hover:text-primary-700">← Validation Lab</a>
        </div>

        <div class="mt-3 flex flex-wrap items-center gap-2">
            <select wire:model.live="symbol" class="rounded-md border-slate-300 text-sm">@foreach ($symbols as $s)<option>{{ $s }}</option>@endforeach</select>
            <select wire:model.live="timeframe" class="rounded-md border-slate-300 text-sm">@foreach ($timeframes as $t)<option>{{ $t }}</option>@endforeach</select>
            <select wire:model.live="factType" class="rounded-md border-slate-300 text-sm">
                <option value="">— fact type —</option>
                @foreach ($types as $t)<option value="{{ $t }}">{{ $t }}</option>@endforeach
            </select>
            @if ($factType !== '')
                <span class="text-xs text-slate-400">version</span>
                <select wire:model.live="versionA" class="rounded-md border-slate-300 text-sm">
                    <option value="">A</option>@foreach ($versions as $v)<option value="{{ $v }}">v{{ $v }}</option>@endforeach
                </select>
                <span class="text-xs text-slate-400">→</span>
                <select wire:model.live="versionB" class="rounded-md border-slate-300 text-sm">
                    <option value="">B</option>@foreach ($versions as $v)<option value="{{ $v }}">v{{ $v }}</option>@endforeach
                </select>
            @endif
        </div>
    </div>

    @if (! $result)
        <div class="rounded-2xl border border-dashed border-slate-200 bg-slate-50 p-8 text-center text-sm text-slate-400">
            @if ($factType !== '' && count($versions) < 2)
                Only one params version present ([{{ implode(', ', $versions) ?: '—' }}]). Bump <code>params_version</code> in config, rebuild, then compare.
            @else
                Pick a fact type and two versions to compare.
            @endif
        </div>
    @else
        {{-- Diff summary --}}
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            @foreach ([['Added', $result['added'], 'text-emerald-600'], ['Removed', $result['removed'], 'text-rose-600'], ['Changed', $result['changed'], 'text-amber-600'], ['Kept', $result['kept'], 'text-slate-500']] as [$label, $n, $c])
                <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                    <p class="text-[11px] font-semibold uppercase tracking-wide {{ $c }}">{{ $label }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums text-slate-900">{{ number_format($n) }}</p>
                </div>
            @endforeach
        </div>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            {{-- Accuracy --}}
            <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="text-sm font-semibold text-slate-900">Accuracy vs reviewed dataset</h2>
                @php $acc = $result['accuracy']; @endphp
                @if ($acc['reviewed'] === 0)
                    <p class="mt-3 text-sm text-slate-400">No reviewed facts for this type yet. Review some in the Lab to get an accuracy delta.</p>
                @else
                    <div class="mt-3 flex items-end gap-3">
                        <div><p class="text-[11px] uppercase text-slate-400">v{{ $result['a']['version'] }}</p><p class="text-2xl font-semibold tabular-nums">{{ $acc['a'] }}%</p></div>
                        <span class="pb-2 text-slate-300">→</span>
                        <div><p class="text-[11px] uppercase text-slate-400">v{{ $result['b']['version'] }}</p><p class="text-2xl font-semibold tabular-nums">{{ $acc['b'] }}%</p></div>
                        <div class="pb-1 text-sm font-semibold {{ $acc['delta'] > 0 ? 'text-emerald-600' : ($acc['delta'] < 0 ? 'text-rose-600' : 'text-slate-400') }}">
                            {{ $acc['delta'] > 0 ? '▲' : ($acc['delta'] < 0 ? '▼' : '=') }} {{ abs($acc['delta']) }}
                        </div>
                    </div>
                    <dl class="mt-3 space-y-1 text-xs text-slate-600">
                        <div class="flex justify-between"><dt>Removed facts marked <span class="text-rose-600">incorrect</span> (good)</dt><dd class="font-semibold text-emerald-600">{{ $acc['good_drops'] }}</dd></div>
                        <div class="flex justify-between"><dt>Removed facts marked <span class="text-emerald-600">correct</span> (bad)</dt><dd class="font-semibold text-rose-600">{{ $acc['bad_drops'] }}</dd></div>
                        <div class="flex justify-between"><dt>Still-wrong facts kept</dt><dd class="font-semibold text-amber-600">{{ $acc['bad_keeps'] }}</dd></div>
                        <div class="flex justify-between border-t border-slate-100 pt-1"><dt>Reviewed sample</dt><dd class="font-semibold">{{ $acc['reviewed'] }}</dd></div>
                    </dl>
                @endif
            </div>

            {{-- Samples --}}
            <div class="lg:col-span-2 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="text-sm font-semibold text-slate-900">Sample changes</h2>
                <div class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    @foreach ([['Removed (in v'.$result['a']['version'].' only)', $result['samples']['removed'], 'text-rose-600'], ['Added (in v'.$result['b']['version'].' only)', $result['samples']['added'], 'text-emerald-600']] as [$label, $rows, $c])
                        <div>
                            <p class="text-[11px] font-semibold uppercase tracking-wide {{ $c }}">{{ $label }}</p>
                            <ul class="mt-1 space-y-0.5 font-mono text-[11px] text-slate-600">
                                @forelse ($rows as $row)
                                    <li>bar {{ $row['formed'] }} · {{ $row['dir'] ?? '' }} · {{ json_encode($row['price_ref']['values'] ?? []) }}</li>
                                @empty
                                    <li class="text-slate-300">none</li>
                                @endforelse
                            </ul>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endif
</div>
