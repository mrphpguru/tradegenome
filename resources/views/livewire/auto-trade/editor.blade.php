{{-- A strategy's or one strategy × market × wallet's rules, opened in place on the Strategies tab (owner 27 Nov 2026:
     "I do not want to leave that page"). $what = 'strategy' | 'cell'; $title. --}}
@php
    $isCell = $what === 'cell';
    $isStrategy = true;
    [$cs, $cm, $cw] = $isCell ? explode('|', $cell) : ['', '', ''];
    $defsHere = $isCell ? $sizeDefs + ['risk_pct' => ['group' => 'Size'] + $ruleDefs['risk_pct']] + $ruleDefs : $ruleDefs;
    $inheritWord = $isCell ? 'Inherit' : 'Default';
@endphp
<div class="mt-4 rounded-2xl border-2 border-primary-200 bg-primary-50/40 p-4 sm:p-5" wire:key="editor-{{ $what }}-{{ $isCell ? $cell : $strategy }}">
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <h4 class="text-base font-semibold text-slate-900">{{ $title }}</h4>
            <p class="mt-0.5 text-xs text-slate-600">
                @if ($isCell)
                    Untick <span class="font-medium">Inherit</span> to give this wallet its own value; ticked = the strategy's rule, else Default.
                @else
                    Untick <span class="font-medium">Default</span> to give this strategy its own value for every market and wallet.
                @endif
            </p>
        </div>
        <button type="button" wire:click="show('strategies')" aria-label="Close"
                class="min-h-[2.75rem] min-w-[2.75rem] shrink-0 rounded-xl border border-slate-200 bg-white text-lg text-slate-600 hover:bg-slate-50">✕</button>
    </div>
    @if ($isCell && $sentence)
        <dl class="mt-3 grid gap-2 rounded-xl bg-white px-4 py-3 text-sm" aria-live="polite">
            @foreach ($sentence as $label => $line)
                <div class="grid gap-x-3 sm:grid-cols-[4.5rem_minmax(0,1fr)]">
                    <dt class="text-xs font-semibold uppercase tracking-[0.12em] text-slate-500 sm:pt-0.5">{{ $label }}</dt>
                    <dd class="text-slate-900">{{ $line }}</dd>
                </div>
            @endforeach
        </dl>
    @endif
    @include('livewire.auto-trade.rules', ['fold' => true])
    @include('livewire.auto-trade.confirm', ['what' => $what])
</div>
