{{-- Every rule draft, one row each (mockup 123). The row changes with the space it has (container query), not the device. --}}
@php
    use App\Domain\PublicLab\Support\RuleDraftList;

    $next = ['need' => 'Review', 'done' => 'See result', 'paper' => 'See paper'];  // an archived row has Restore
    $grid = 'grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-1 @4xl:grid-cols-[minmax(0,1fr)_7.5rem_8.5rem_9rem_4rem_9.75rem] @4xl:items-center @4xl:gap-4';
@endphp
<div class="@container space-y-3" @if ($busy) wire:poll.15s @endif>
    <div class="flex flex-wrap gap-2">
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="Search by name or rule" aria-label="Search by name or rule" class="{{ $input }} w-full sm:w-96">
        <select wire:model.live="market" aria-label="Market" class="{{ $input }} min-w-0 flex-1 pr-8 sm:flex-none">
            <option value="">All markets</option>
            @foreach ($marketNames as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
        </select>
        <select wire:model.live="sort" aria-label="Sort" class="{{ $input }} min-w-0 flex-1 pr-8 sm:flex-none">
            @foreach (RuleDraftList::SORTS as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach
        </select>
    </div>

    <div class="flex gap-1.5 overflow-x-auto p-0.5 [scrollbar-width:none]" role="group" aria-label="Status">
        @foreach (['' => 'All'] + RuleDraftList::GROUPS as $g => $label)
            @php $on = $status === $g; @endphp
            <button type="button" wire:click="show('{{ $g }}')" wire:key="tab-{{ $g ?: 'all' }}" aria-pressed="{{ $on ? 'true' : 'false' }}"
                    class="min-h-11 shrink-0 rounded-full border px-3 text-sm font-medium transition sm:min-h-9 {{ $on ? 'border-tg-ink bg-tg-ink text-tg-bg' : 'border-slate-300 bg-white text-slate-600 hover:text-slate-900' }}">{{ $label }} <span class="ml-0.5 font-mono text-xs tabular-nums">{{ $counts[$g] }}</span></button>
        @endforeach
    </div>

    <section class="{{ $card }}" aria-label="Strategies" wire:loading.class="opacity-60" wire:target="search,market,sort,show,sortBy">
        @if ($none)
            <x-empty-state title="No rule drafts yet" description="Build a strategy, or wait for a video request: the AI writes its rules the night after, and the draft appears here and on Telegram." />
        @elseif ($rows->isEmpty())
            <div class="px-4 py-10 text-center text-sm text-slate-600">
                <p>Nothing matches.</p>
                <button type="button" wire:click="clearFilters" class="{{ $btn }} mt-3">Clear the search and filters</button>
            </div>
        @else
            <div class="{{ $grid }} hidden border-b border-slate-200 bg-slate-50 px-4 py-2 text-xs font-medium text-slate-500 @4xl:grid">
                <button type="button" wire:click="sortBy('name')" class="text-left hover:text-slate-900 {{ $sort === 'name' ? 'text-slate-900' : '' }}">Strategy{{ $sort === 'name' ? ' ↑' : '' }}</button>
                <span>Market</span><span>Stage</span>
                <button type="button" wire:click="sortBy('best')" class="text-right hover:text-slate-900 {{ $sort === 'best' ? 'text-slate-900' : '' }}">Backtest, after costs{{ $sort === 'best' ? ' ↓' : '' }}</button>
                <button type="button" wire:click="sortBy('date')" class="text-left hover:text-slate-900 {{ $sort === 'date' ? 'text-slate-900' : '' }}">Updated{{ $sort === 'date' ? ' ↓' : '' }}</button>
                <span class="sr-only">Next step</span>
            </div>
            <ul class="divide-y divide-slate-100">
                @foreach ($rows as $r)
                    @php
                        $href = route('system.lab-requests', ['draft' => $r['id']] + $filters);
                        $need = $r['group'] === 'need';
                        $date = $r['updated']?->timezone('Asia/Kolkata')->format('j M');
                    @endphp
                    <li class="{{ $grid }} relative px-4 py-3 transition hover:bg-slate-50" wire:key="dr{{ $r['id'] }}">
                        <div class="min-w-0">
                            <a href="{{ $href }}" wire:navigate title="{{ $r['name'] }}" class="block truncate text-sm font-semibold text-slate-900 after:absolute after:inset-0">{{ $r['name'] }}</a>
                            <p class="truncate text-xs text-slate-500 @4xl:hidden">{{ $r['market'] }}@if ($r['tf']) · {{ $r['tf'] }}@endif · {{ $date }}</p>
                            <p class="hidden truncate text-xs text-slate-500 @4xl:block" title="{{ $r['rule'] }}">#{{ $r['id'] }}@if ($r['rule']) · {{ $r['rule'] }}@endif</p>
                        </div>
                        <div class="hidden text-sm text-slate-900 @4xl:block">{{ $r['market'] }}<p class="text-xs text-slate-500">{{ $r['tf'] }}</p></div>
                        <div class="col-start-1 row-start-2 flex items-center gap-2.5 @4xl:col-start-auto @4xl:row-start-auto @4xl:block">
                            <p class="whitespace-nowrap text-xs font-medium @4xl:whitespace-normal {{ $need ? 'text-amber-700' : 'text-slate-700' }}">{{ $r['stage'] }}</p>
                            <span class="hidden w-12 shrink-0 gap-0.5 @md:flex @4xl:mt-1.5 @4xl:w-26" aria-hidden="true">
                                @for ($i = 1; $i <= 4; $i++)<i class="h-1 flex-1 rounded-sm {{ $i <= $r['step'] ? ($need ? 'bg-amber-600' : 'bg-primary-600') : 'bg-slate-300' }}"></i>@endfor
                            </span>
                        </div>
                        <div class="col-start-2 row-start-1 text-right @4xl:col-start-auto @4xl:row-start-auto">
                            @if ($r['result'])
                                <p class="font-mono text-sm font-medium tabular-nums {{ $tone($r['result']['net']) }}">{{ RuleDraftList::money($r['result']['net'], $r['result']['unit']) }}</p>
                                <p class="whitespace-nowrap text-xs text-slate-500">{{ $r['result']['trades'] }} {{ \Illuminate\Support\Str::plural('trade', $r['result']['trades']) }}@if ($r['result']['won'] !== null) · {{ $r['result']['won'] }}% won @endif</p>
                            @else
                                <p class="text-xs text-slate-500">Not tested</p>
                            @endif
                        </div>
                        <p class="hidden text-xs text-slate-500 @4xl:block">{{ $date }}</p>
                        <div class="relative z-1 col-start-2 row-start-2 flex items-center gap-1 justify-self-end @4xl:col-start-auto @4xl:row-start-auto">
                            @if ($r['group'] === 'arch')
                                <button type="button" wire:click="restore({{ $r['id'] }})" wire:loading.attr="disabled" class="{{ $btn }} @4xl:w-29" aria-label="Restore: {{ $r['name'] }}">Restore</button>
                            @elseif ($r['can_test'])
                                <button type="button" wire:click="backtest({{ $r['id'] }})" wire:loading.attr="disabled" wire:target="backtest({{ $r['id'] }})" class="{{ $btn }} @4xl:w-29">Run backtest</button>
                            @elseif (isset($next[$r['group']]))
                                <a href="{{ $href }}" wire:navigate class="{{ $need ? $btnMain : $btn }} @4xl:w-29" aria-label="{{ $next[$r['group']] }}: {{ $r['name'] }}">{{ $next[$r['group']] }}</a>
                            @endif
                            <button type="button" x-data x-on:click.stop="$dispatch('retire-menu', { id: {{ $r['id'] }}, archived: {{ $r['group'] === 'arch' ? 'true' : 'false' }}, at: $el.getBoundingClientRect() })" aria-haspopup="menu" aria-label="Archive or delete {{ $r['name'] }}" class="inline-grid h-11 w-11 shrink-0 place-items-center rounded-lg text-slate-600 hover:bg-slate-100 sm:h-9 sm:w-9"><svg viewBox="0 0 24 24" fill="currentColor" class="h-4.5 w-4.5" aria-hidden="true"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg></button>
                        </div>
                    </li>
                @endforeach
            </ul>
            <div class="flex items-center justify-between gap-4 border-t border-slate-200 px-4 py-2.5 text-xs text-slate-500">
                <span>Showing {{ $rows->count() }} of {{ $matching }}</span>
                @if ($matching > $rows->count())<button type="button" wire:click="more" class="{{ $btn }}">Show more</button>@endif
            </div>
        @endif
    </section>
</div>
