{{-- Every strategy, one row each with its versions together (mockups 123, 127, 128): the latest work first, what waits for the owner folded at the end.
     A row opens its strategy; Select archives or deletes several. It changes with the space it has (container query). --}}
@php
    use App\Domain\PublicLab\Support\RuleDraftList;

    $main = ['' => 'All', 'done' => 'Tested', 'paper' => 'On paper', 'need' => 'Needs you'];
    $more = array_diff_key(RuleDraftList::GROUPS, $main);
    $chips = array_filter([
        'market' => $market !== '' ? ($marketNames[$market] ?? $market) : null,
        'status' => isset($more[$status]) ? $more[$status] : null,
        'sort' => $sort !== 'date' ? RuleDraftList::SORTS[$sort] ?? null : null,
    ]);
    $groups = $folds ? $rows->groupBy(fn ($r) => RuleDraftList::when($r['updated'])) : collect(['' => $rows]);
@endphp
<div class="@container space-y-3" @if ($busy) wire:poll.15s @endif
     x-data="{ filter: false, on: false, ids: [], of: {}, flip(id, versions) { this.of[id] = versions; this.ids = this.ids.includes(id) ? this.ids.filter(i => i !== id) : [...this.ids, id] }, all() { return this.ids.flatMap(i => this.of[i]) }, stop() { this.on = false; this.ids = [] } }"
     x-on:rows-retired.window="stop()">
    <div class="space-y-3 @4xl:flex @4xl:items-end @4xl:gap-6 @4xl:space-y-0">
        <div class="flex gap-2 @4xl:w-96">
            <input type="search" wire:model.live.debounce.300ms="search" placeholder="Search" aria-label="Search by name or rule" class="{{ $input }} min-w-0 flex-1">
            <button type="button" x-on:click="filter = ! filter" x-bind:aria-expanded="filter" aria-controls="draft-filter" aria-label="Filter and sort" class="{{ $btn }} w-11 shrink-0 !px-0 sm:min-h-10 sm:w-10"><svg viewBox="0 0 24 24" class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M7 12h10M10 17h4"/></svg></button>
        </div>
        <div class="grid grid-cols-4 border-b border-slate-300 @4xl:w-104" role="group" aria-label="Status">
            @foreach ($main as $g => $label)
                @php $on = $status === $g; @endphp
                <button type="button" wire:click="show('{{ $g }}')" wire:key="tab-{{ $g ?: 'all' }}" aria-pressed="{{ $on ? 'true' : 'false' }}"
                        class="-mb-px min-h-12 border-b-2 pb-1 text-center text-xs leading-tight transition sm:text-sm {{ $on ? 'border-primary-600 font-semibold text-slate-900' : 'border-transparent text-slate-600 hover:text-slate-900' }}"><span class="block font-mono text-base font-medium tabular-nums text-slate-900">{{ $counts[$g] }}</span>{{ $label }}</button>
            @endforeach
        </div>
    </div>

    <div id="draft-filter" x-show="filter" x-cloak class="{{ $card }} grid grid-cols-1 gap-3 p-4 @2xl:grid-cols-2">
        <label class="grid gap-1 text-xs text-slate-600">Market
            <select wire:model.live="market" class="{{ $input }} w-full pr-8">
                <option value="">All markets</option>
                @foreach ($marketNames as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
            </select>
        </label>
        <label class="grid gap-1 text-xs text-slate-600">Order
            <select wire:model.live="sort" class="{{ $input }} w-full pr-8">
                @foreach (RuleDraftList::SORTS as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach
            </select>
        </label>
        <div class="flex flex-wrap gap-2 @2xl:col-span-2">
            @foreach ($more as $g => $label)
                <button type="button" wire:click="show('{{ $status === $g ? '' : $g }}')" aria-pressed="{{ $status === $g ? 'true' : 'false' }}" class="{{ $btn }} {{ $status === $g ? '!border-primary-600 !text-primary-700' : '' }}">{{ $label }}, {{ $counts[$g] }}</button>
            @endforeach
        </div>
    </div>

    <div class="flex min-h-11 items-center justify-between gap-2 text-xs text-slate-600">
        <div class="flex min-w-0 flex-wrap items-center gap-2">
            @forelse ($chips as $what => $label)
                <button type="button" wire:click="{{ $what === 'status' ? "show('')" : ($what === 'sort' ? "sortBy('date')" : "\$set('market', '')") }}" wire:key="chip-{{ $what }}" aria-label="Remove: {{ $label }}" class="min-h-9 rounded-full bg-primary-50 px-3 font-medium text-primary-700">{{ $label }} <span aria-hidden="true">×</span></button>
            @empty
                <span>Last worked on first</span>
            @endforelse
        </div>
        @unless ($none)<button type="button" x-on:click="on ? stop() : on = true" x-bind:aria-pressed="on" class="min-h-11 shrink-0 px-1 text-sm font-medium text-primary-600 hover:text-primary-700" x-text="on ? 'Done' : 'Select'">Select</button>@endunless
    </div>

    <section aria-label="Strategies" wire:loading.class="opacity-60" wire:target="search,market,sort,show,sortBy" class="space-y-3">
        @if ($none)
            <div class="{{ $card }}"><x-empty-state title="No rule drafts yet" description="Build a strategy, or wait for a video request: the AI writes its rules the night after, and the draft appears here and on Telegram." /></div>
        @elseif ($rows->isEmpty() && $needs->isEmpty())
            <div class="{{ $card }} px-4 py-10 text-center text-sm text-slate-600">
                <p>Nothing matches.</p>
                <button type="button" wire:click="clearFilters" class="{{ $btn }} mt-3">Clear the search and filters</button>
            </div>
        @else
            @foreach ($groups as $title => $group)
                @continue($group->isEmpty())
                <div wire:key="group-{{ $title ?: 'all' }}">
                    @if ($title !== '')<h2 class="mb-1.5 text-sm font-semibold text-slate-600">{{ $title }}</h2>@endif
                    <ul class="{{ $card }} divide-y divide-slate-100">
                        @foreach ($group as $r)@include('livewire.admin.partials.rule-draft-row')@endforeach
                    </ul>
                </div>
            @endforeach
            @foreach ($papers as $p)
                @if ($p['rows'])@include('livewire.admin.partials.run-trades', ['r' => $p['run'], 'list' => $p['rows'], 'listId' => 'paper-'.$p['run']->id, 'listName' => 'on paper'])@endif
                @if ($p['test_rows'])@include('livewire.admin.partials.run-trades', ['r' => $p['run'], 'list' => $p['test_rows']])@endif
            @endforeach
            @if ($needs->isNotEmpty())
                <details class="{{ $card }} group" wire:key="needs" wire:ignore.self @if ($rows->isEmpty()) open @endif>
                    <summary class="flex min-h-12 cursor-pointer list-none items-center gap-2 px-4 text-sm font-semibold text-slate-900 [&::-webkit-details-marker]:hidden">{{ $needs->count() }} {{ $needs->count() === 1 ? 'draft needs' : 'drafts need' }} you <span class="font-normal text-xs text-slate-500">to fix or approve</span>
                        <svg viewBox="0 0 24 24" class="ml-auto h-4 w-4 text-slate-500 transition group-open:rotate-180" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
                    <ul class="divide-y divide-slate-100 border-t border-slate-100">
                        @foreach ($needs as $r)@include('livewire.admin.partials.rule-draft-row')@endforeach
                    </ul>
                </details>
            @endif
            <div class="flex min-h-11 items-center justify-between gap-4 text-xs text-slate-500">
                <span>Showing {{ $rows->count() + $needs->count() }} of {{ $matching + $needs->count() }}</span>
                @if ($matching > $rows->count())<button type="button" wire:click="more" class="{{ $btn }}">Show more</button>@endif
            </div>
        @endif
    </section>

    <div x-show="on" x-cloak class="sticky bottom-0 z-10 -mx-1 flex items-center gap-2 border-t border-slate-300 bg-white p-3">
        <span class="mr-auto text-sm text-slate-600"><b class="font-mono text-slate-900" x-text="ids.length">0</b> selected</span>
        <button type="button" x-bind:disabled="! ids.length" x-on:click="$wire.archiveMany(all())" wire:loading.attr="disabled" class="{{ $btn }}">Archive</button>
        <button type="button" x-bind:disabled="! ids.length" x-on:click="$wire.askDeleteMany(all())" wire:loading.attr="disabled" class="{{ $btn }} !text-rose-600">Delete…</button>
    </div>
</div>
