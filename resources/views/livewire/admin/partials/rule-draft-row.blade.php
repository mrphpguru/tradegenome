{{-- One strategy in the list ($r, a RuleDraftList row). Phone: name, rule and state beside the result. Wide: columns. --}}
@php
    use App\Domain\PublicLab\Support\RuleDraftList;

    $href = route('system.lab-requests', ['draft' => $r['id']] + $filters);
    $need = $r['group'] === 'need';
    $date = $r['updated']?->timezone('Asia/Kolkata')->format('j M');
    $line = $lines[$r['id']] ?? null;
    $p = ($papers ?? [])[$r['paper_run'] ?? 0] ?? null;  // the On paper list: its paper numbers beside the backtest's
    $won = ($r['result']['won'] ?? null) !== null ? ', '.$r['result']['won'].'% won' : '';
@endphp
<li class="relative flex {{ $p ? 'flex-wrap' : '' }} gap-3 px-4 py-3 transition hover:bg-slate-50 @4xl:items-center @4xl:gap-5" x-bind:class="ids.includes({{ $r['id'] }}) && 'bg-primary-50'" wire:key="dr{{ $r['id'] }}">
    <button type="button" x-show="on" x-cloak x-on:click="flip({{ $r['id'] }}, @js($r['ids']))" role="checkbox" x-bind:aria-checked="ids.includes({{ $r['id'] }})" aria-label="Select {{ $r['name'] }}"
            class="shrink-0 self-start pt-0.5 after:absolute after:inset-0 after:z-2 @4xl:self-center"><span class="grid h-5 w-5 place-items-center rounded border-2" x-bind:class="ids.includes({{ $r['id'] }}) ? 'border-primary-600 bg-primary-600 text-white' : 'border-slate-400 text-transparent'"><svg viewBox="0 0 12 12" class="h-3 w-3" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" aria-hidden="true"><path d="m2.5 6.5 2.5 2.5 4.5-6"/></svg></span></button>
    <div class="min-w-0 flex-1">
        <a href="{{ $href }}" wire:navigate class="block text-[0.9375rem] font-semibold leading-snug text-slate-900 [overflow-wrap:anywhere] after:absolute after:inset-0">{{ $r['name'] }}</a>
        @if ($r['rule'])<p class="line-clamp-2 text-xs leading-relaxed text-slate-600 @4xl:line-clamp-1" title="{{ $r['rule'] }}">{{ $r['rule'] }}</p>@endif
        <p class="text-xs leading-relaxed text-slate-500 @4xl:hidden">{{ $r['market'] }}@if ($r['tf']), {{ $r['tf'] }}@endif · <span class="{{ $need ? 'font-medium text-amber-700' : '' }}">{{ $r['stage'] }}</span></p>
    </div>
    <p class="hidden w-28 shrink-0 text-sm text-slate-600 @4xl:block">{{ $r['market'] }}@if ($r['tf']), {{ $r['tf'] }}@endif</p>
    <p class="hidden w-44 shrink-0 text-sm @4xl:block {{ $need ? 'font-medium text-amber-700' : 'text-slate-600' }}">{{ $r['stage'] }}</p>
    @unless ($p)<div class="shrink-0 text-right @4xl:flex @4xl:w-64 @4xl:items-center @4xl:justify-end @4xl:gap-4">
        @if ($r['result'])
            @if ($line)
                <svg viewBox="0 0 72 30" preserveAspectRatio="none" class="mb-0.5 ml-auto h-6 w-18 overflow-visible @4xl:m-0 @4xl:h-8 @4xl:w-24 {{ $r['result']['net'] > 0 ? 'text-emerald-600' : 'text-rose-600' }}" aria-hidden="true"><path d="M0 {{ $line['zero'] }}H72" stroke="var(--tg-rule-2)" stroke-dasharray="2 3" vector-effect="non-scaling-stroke"/><path d="{{ $line['path'] }}" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round" vector-effect="non-scaling-stroke"/></svg>
            @endif
            <div class="@4xl:w-36">
                <p class="font-mono text-[0.9375rem] font-medium tabular-nums {{ $tone($r['result']['net']) }}">{{ RuleDraftList::money($r['result']['net'], $r['result']['unit']) }}</p>
                <p class="whitespace-nowrap text-xs text-slate-600">@isset ($r['result']['says']){{ $r['result']['says'] }}@else{{ $r['result']['trades'] }} {{ \Illuminate\Support\Str::plural('trade', $r['result']['trades']) }}{{ $won }}@endisset</p>
            </div>
        @elseif ($r['group'] === 'arch')
            <button type="button" wire:click="restore({{ $r['id'] }})" wire:loading.attr="disabled" class="{{ $btn }} relative z-1" aria-label="Restore: {{ $r['name'] }}">Restore</button>
        @elseif ($r['can_test'])
            <button type="button" wire:click="backtest({{ $r['id'] }})" wire:loading.attr="disabled" wire:target="backtest({{ $r['id'] }})" class="{{ $btn }} relative z-1">Run backtest</button>
        @endif
        @if ($r['group'] === 'arch' && $r['result'])
            <button type="button" wire:click="restore({{ $r['id'] }})" wire:loading.attr="disabled" class="{{ $btn }} relative z-1 mt-1 @4xl:m-0" aria-label="Restore: {{ $r['name'] }}">Restore</button>
        @endif
    </div>@endunless
    <p class="hidden w-14 shrink-0 text-right text-xs text-slate-500 @4xl:block">{{ $date }}</p>
    <button type="button" x-show="! on" x-on:click.stop="$dispatch('retire-menu', { id: {{ $r['id'] }}, ids: @js($r['ids']), what: '{{ $r['versions'] > 1 ? 'all '.$r['versions'].' versions' : '' }}', archived: {{ $r['group'] === 'arch' ? 'true' : 'false' }}, at: $el.getBoundingClientRect() })" aria-haspopup="menu" aria-label="Archive or delete {{ $r['name'] }}" class="relative z-1 hidden h-9 w-9 shrink-0 place-items-center rounded-lg text-slate-500 hover:bg-slate-100 @4xl:grid"><svg viewBox="0 0 24 24" fill="currentColor" class="h-4.5 w-4.5" aria-hidden="true"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg></button>
    @if ($p)@include('livewire.admin.partials.paper-compare')@endif
</li>
