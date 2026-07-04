<div class="space-y-6">

    {{-- Header --}}
    <header class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-lg font-semibold text-slate-900">Strategy Library</h1>
            <p class="mt-0.5 text-sm text-slate-500">Proven strategies to start from — study, then clone into the Strategy Lab</p>
        </div>
    </header>

    {{-- Summary cards --}}
    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        @php
            $cards = [
                ['label' => 'Total',        'value' => $stats['total'],        'dot' => 'bg-slate-400'],
                ['label' => 'Deployable',   'value' => $stats['deployable'],   'dot' => 'bg-emerald-500'],
                ['label' => 'Reference',    'value' => $stats['reference'],    'dot' => 'bg-amber-500'],
                ['label' => 'Encyclopedia', 'value' => $stats['encyclopedia'], 'dot' => 'bg-slate-300'],
            ];
        @endphp
        @foreach ($cards as $c)
            <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
                <div class="flex items-center gap-2 text-[11px] font-semibold uppercase tracking-wide text-slate-400">
                    <span class="h-1.5 w-1.5 rounded-full {{ $c['dot'] }}"></span>{{ $c['label'] }}
                </div>
                <div class="mt-2 font-mono text-3xl font-semibold tabular-nums text-slate-900">{{ $c['value'] }}</div>
            </div>
        @endforeach
    </div>

    {{-- Filters --}}
    <div class="flex flex-wrap items-center gap-2 rounded-2xl border border-slate-200 bg-white p-3 shadow-sm">
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="Search strategies…"
            class="w-48 rounded-md border-slate-300 text-sm focus:border-primary-500 focus:ring-primary-500">
        <select wire:model.live="category" class="rounded-md border-slate-300 text-sm">
            <option value="">All categories</option>
            @foreach ($categories as $cat)
                <option value="{{ $cat }}">{{ $cat }}</option>
            @endforeach
        </select>
        <select wire:model.live="difficulty" class="rounded-md border-slate-300 text-sm">
            <option value="">Any difficulty</option>
            <option value="beginner">Beginner</option>
            <option value="intermediate">Intermediate</option>
            <option value="advanced">Advanced</option>
        </select>
        <label class="inline-flex items-center gap-1.5 text-sm text-slate-600">
            <input type="checkbox" wire:model.live="deployableOnly" class="rounded border-slate-300 text-primary-600 focus:ring-primary-500">
            Deployable only
        </label>
        <span class="ml-auto text-xs text-slate-400">{{ $shown }} shown</span>
        <button wire:click="clearFilters" class="text-xs font-medium text-primary-600 hover:text-primary-700">Clear</button>
    </div>

    {{-- Catalog --}}
    @forelse ($groups as $category => $entries)
        <section>
            <h2 class="mb-3 text-sm font-semibold text-slate-900">{{ $category }}</h2>
            <div class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                @foreach ($entries as $entry)
                    @php
                        $tier = $entry->tier->value;
                        $badge = [
                            'deployable'   => ['bg-emerald-50 text-emerald-700 ring-emerald-600/20', 'Deployable'],
                            'reference'    => ['bg-amber-50 text-amber-700 ring-amber-600/20', 'Reference'],
                            'encyclopedia' => ['bg-slate-100 text-slate-600 ring-slate-500/20', 'Encyclopedia'],
                        ][$tier];
                    @endphp
                    <a href="{{ route('library.strategy', ['strategy' => $entry->id]) }}" wire:navigate
                        class="group flex flex-col rounded-2xl border border-slate-200 bg-white p-4 shadow-sm transition hover:border-primary-300 hover:shadow-md">
                        <div class="flex items-start justify-between gap-2">
                            <h3 class="text-sm font-semibold text-slate-900 group-hover:text-primary-700">{{ $entry->name }}</h3>
                            <div class="flex shrink-0 items-center gap-1">
                                @if ($entry->verified)
                                    <span class="rounded-full bg-sky-50 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-sky-700 ring-1 ring-inset ring-sky-600/20">Verified</span>
                                @endif
                                <span class="rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide ring-1 ring-inset {{ $badge[0] }}">{{ $badge[1] }}</span>
                            </div>
                        </div>
                        <p class="mt-0.5 text-[11px] font-medium uppercase tracking-wide text-slate-400">
                            {{ $entry->profile->family->label() }} · {{ ucfirst($entry->profile->difficulty) }}
                        </p>
                        <p class="mt-2 line-clamp-3 text-sm text-slate-600">{{ $entry->profile->summary() }}</p>
                        @if (! empty($entry->profile->tags))
                            <div class="mt-3 flex flex-wrap gap-1">
                                @foreach (array_slice($entry->profile->tags, 0, 4) as $tag)
                                    <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-500">#{{ $tag }}</span>
                                @endforeach
                            </div>
                        @endif
                        @if ($entry->verified && $entry->reference)
                            <p class="mt-3 border-t border-slate-100 pt-2 font-mono text-[11px] text-slate-500">
                                Ref · {{ number_format($entry->reference->trades) }} trades ·
                                @if ($entry->reference->metric('profit_factor') !== null) PF {{ number_format($entry->reference->metric('profit_factor'), 2) }} · @endif
                                @if ($entry->reference->metric('max_drawdown_pct') !== null) DD {{ number_format($entry->reference->metric('max_drawdown_pct'), 1) }}% @endif
                            </p>
                        @endif
                    </a>
                @endforeach
            </div>
        </section>
    @empty
        <div class="rounded-2xl border border-dashed border-slate-200 bg-white px-5 py-10 text-center">
            <p class="text-sm font-medium text-slate-600">No strategies match your filters</p>
            <p class="mt-1 text-xs text-slate-400">Try clearing filters, or run <code class="text-slate-500">php artisan library:seed</code>.</p>
        </div>
    @endforelse
</div>
