{{-- Archive / restore / delete (mockup 124): the ⋯ menu, the question and the line at the bottom. Menu and question open in the browser's top layer, so the list's card never clips them. --}}
@php
    $trades = fn (int $n, string $kind = '') => $n.' '.$kind.\Illuminate\Support\Str::plural('trade', $n);
    $item = 'block min-h-11 w-full rounded-md px-3 text-left text-sm font-medium hover:bg-slate-50 focus:bg-slate-50';
    $btnKill = 'inline-flex min-h-11 items-center justify-center whitespace-nowrap rounded-lg bg-rose-600 px-3.5 py-1 text-sm font-medium text-white transition hover:bg-rose-700 disabled:opacity-60 sm:min-h-9';
@endphp
<div wire:ignore x-data="{ id: null, ids: [], what: '', archived: false, from: 0,
        show(d) {
            this.id = d.id; this.ids = d.ids ?? []; this.what = d.what ? ' ' + d.what : ''; this.archived = d.archived;
            const m = this.$refs.menu, high = 104;
            m.style.left = Math.max(8, d.at.right - 224) + 'px';
            m.style.top = (d.at.bottom + high > innerHeight ? d.at.top - high : d.at.bottom + 4) + 'px';
            this.from = scrollY;
            m.showPopover();
            this.$nextTick(() => m.querySelector('button:not([style*=none])')?.focus());
        },
        pick(what) { this.$refs.menu.hidePopover(); this.ids.length > 1 ? this.$wire.call(what + 'Many', this.ids) : this.$wire.call(what, this.id); } }"
     x-on:retire-menu.window="show($event.detail)" x-on:scroll.window="Math.abs(scrollY - from) > 4 && $refs.menu.matches(':popover-open') && $refs.menu.hidePopover()">
    <div x-ref="menu" popover role="menu" aria-label="Archive or delete" class="fixed m-0 w-56 rounded-xl border border-slate-300 bg-white p-1 text-slate-900 shadow-lg">
        <button type="button" role="menuitem" x-show="! archived" x-on:click="pick('archive')" x-text="'Archive' + what" class="{{ $item }}">Archive</button>
        <button type="button" role="menuitem" x-show="archived" x-on:click="pick('restore')" class="{{ $item }}">Restore</button>
        <button type="button" role="menuitem" x-on:click="pick('askDelete')" x-text="'Delete' + what + '…'" class="{{ $item }} text-rose-600">Delete…</button>
    </div>
</div>

@if ($question)
    @php $del = $question['kind'] === 'delete'; @endphp
    <dialog wire:key="ask-{{ $question['id'] }}-{{ $question['kind'] }}" wire:ignore.self x-data x-init="$el.showModal()" x-on:cancel.prevent="$wire.cancelAsk()" aria-labelledby="ask-h"
            class="m-auto w-[min(29rem,calc(100vw-2rem))] rounded-xl border border-slate-300 bg-white p-5 text-slate-900 backdrop:bg-black/45">
        <h2 id="ask-h" class="text-lg font-semibold [overflow-wrap:anywhere]">{{ $del ? 'Delete' : 'Archive' }} “{{ $question['name'] }}”?</h2>
        <dl class="my-4 space-y-3 text-sm [&_dd]:mt-0.5 [&_dd]:text-slate-600 [&_dt]:font-semibold">
            @if ($del)
                @if ($question['shared'])
                    <div><dt>This draft goes for good</dt><dd>Another draft uses the same rule, so the rule, its backtests and paper trades stay with that one. This cannot be undone.</dd></div>
                @else
                    <div><dt>Gone for good</dt><dd>{{ match (true) {
                        $question['paper_trades'] > 0 => 'The rule, its backtests and its '.$trades($question['paper_trades'], 'paper ').'.',
                        $question['tested'] => 'The rule and its backtests.',
                        default => 'The rule.',
                    } }} This cannot be undone.</dd></div>
                @endif
                @if ($question['on_paper'])<div><dt>Paper trading stops</dt><dd>No more paper trades or Telegram cards from it.</dd></div>@endif
                @if ($question['real_trades'])<div><dt>Your real trades stay</dt><dd>{{ $trades($question['real_trades']) }} in your journal used this strategy. The strategy’s name and the profit and loss stay with them.</dd></div>@endif
                <div><dt>One line is kept</dt><dd>Its name, last result and today’s date, so a video request does not bring it back.</dd></div>
            @else
                <div><dt>Paper trading stops</dt><dd>No more paper trades or Telegram cards from it. A paper trade that is still open is not counted.</dd></div>
                <div><dt>Everything is kept</dt><dd>The rule, the backtests{{ $question['paper_trades'] > 0 ? ' and its '.$trades($question['paper_trades'], 'paper ') : '' }}. You can restore it any time; it comes back with paper stopped.</dd></div>
            @endif
        </dl>
        <div class="flex flex-wrap justify-end gap-2 [&>button]:flex-auto sm:[&>button]:flex-none">
            <button type="button" autofocus wire:click="cancelAsk" class="{{ $btn }}">Cancel</button>
            @if ($del && ! $question['archived'])<button type="button" wire:click="archive({{ $question['id'] }})" wire:loading.attr="disabled" class="{{ $btn }}">Archive instead</button>@endif
            @if ($del)
                <button type="button" wire:click="delete({{ $question['id'] }})" wire:loading.attr="disabled" class="{{ $btnKill }}">Delete</button>
            @else
                <button type="button" wire:click="archive({{ $question['id'] }})" wire:loading.attr="disabled" class="{{ $btnMain }}">Archive</button>
            @endif
        </div>
    </dialog>
@endif

@if ($askingMany)
    <dialog wire:key="ask-many" wire:ignore.self x-data x-init="$el.showModal()" x-on:cancel.prevent="$wire.cancelAsk()" aria-labelledby="ask-many-h"
            class="m-auto w-[min(29rem,calc(100vw-2rem))] rounded-xl border border-slate-300 bg-white p-5 text-slate-900 backdrop:bg-black/45">
        @php $n = count($askingMany['ids']); @endphp
        <h2 id="ask-many-h" class="text-lg font-semibold">{{ $askingMany['of'] ? 'Delete '.$n.' versions of “'.$askingMany['of'].'”?' : 'Delete '.$n.' '.\Illuminate\Support\Str::plural('strategy', $n).'?' }}</h2>
        <ul class="my-3 max-h-48 list-disc space-y-0.5 overflow-y-auto pl-5 text-sm text-slate-600 [overflow-wrap:anywhere]">@foreach ($askingMany['names'] as $name)<li>{{ $name }}</li>@endforeach</ul>
        <p class="mb-4 text-sm text-slate-600">Their rules, backtests and paper trades go for good. This cannot be undone.@if ($askingMany['left']) {{ $askingMany['left'] }} more on paper or with real trades in your journal {{ $askingMany['left'] === 1 ? 'stays' : 'stay' }}; delete {{ $askingMany['left'] === 1 ? 'it' : 'them' }} one by one.@endif</p>
        <div class="flex flex-wrap justify-end gap-2 [&>button]:flex-auto sm:[&>button]:flex-none">
            <button type="button" autofocus wire:click="cancelAsk" class="{{ $btn }}">Cancel</button>
            <button type="button" wire:click="deleteMany" wire:loading.attr="disabled" class="{{ $btnKill }}">Delete {{ $n }}</button>
        </div>
    </dialog>
@endif

@if ($toast)
    <div wire:key="toast-{{ $toast['n'] }}" x-data="{ on: true }" x-init="setTimeout(() => on = false, 8000)" x-show="on" role="status"
         class="fixed bottom-6 left-1/2 z-40 flex w-max max-w-[calc(100vw-2rem)] -translate-x-1/2 items-center gap-3 rounded-xl bg-tg-ink px-4 py-1 text-sm text-tg-bg shadow-lg">
        <span class="py-2">{{ $toast['text'] }}</span>
        @if ($toast['undo'])<button type="button" wire:click="restore({{ $toast['undo'] }})" class="min-h-11 px-1 font-semibold underline underline-offset-2 sm:min-h-9">Undo</button>@endif
    </div>
@endif
