{{-- One rule draft on its own screen (mockups 123, 125): what it is, where it stands, its result and the next step on top; then the rule beside its tests, paper and history. Two columns by the space there is, not by the device. --}}
@php
    use App\Domain\PublicLab\Support\RuleDraftList;

    $open = in_array($draft->status->value, ['pending', 'needs_person'], true);
    $stepNames = ['Draft', 'Approved', 'Backtest', 'Paper', 'Live'];
    $runPill = ['queued' => 'bg-slate-100 text-slate-700', 'running' => 'bg-primary-50 text-primary-700', 'done' => 'bg-emerald-50 text-emerald-700', 'failed' => 'bg-rose-50 text-rose-700'];
    $verdictTone = fn ($c) => match ($c) { 'held_up' => 'bg-emerald-50 text-emerald-700', 'did_not_hold_up' => 'bg-rose-50 text-rose-700', default => 'bg-amber-50 text-amber-800' };
    $ist = fn ($t) => $t?->timezone('Asia/Kolkata')->format('j M, g:i A');
    $r1 = fn ($v) => $v === null ? '—' : (($v > 0 ? '+' : ($v < 0 ? '−' : '')).number_format(abs((float) $v), 1));
    $fold = 'group '.$card;
    $foldHead = 'flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 px-4 py-2 text-sm font-semibold text-slate-900 hover:bg-slate-50 [&::-webkit-details-marker]:hidden';
    $chev = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="h-4 w-4 shrink-0 text-slate-500 transition group-open:rotate-180" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
    $built = $draft->model === 'builder';
    $ownList = $own && ! empty($tradeLists[$own->id]) ? $own->id : null;
    $starts = collect($lines)->first(fn ($l) => $l['label'] === 'Step 1') ?? ($lines[0] ?? null);
@endphp
<div class="@container -mt-5 space-y-3 sm:-mt-4">
    <div>
        <div class="flex items-center justify-between gap-2">
            <a href="{{ route('system.lab-requests', $filters) }}" wire:navigate class="inline-flex min-h-11 items-center text-sm font-medium text-primary-600 hover:text-primary-700">← Ideas and rule drafts</a>
            <button type="button" x-data x-on:click.stop="$dispatch('retire-menu', { id: {{ $draft->id }}, archived: {{ $draft->archived_at ? 'true' : 'false' }}, what: '{{ $family ? 'version '.$family['n'] : '' }}', at: $el.getBoundingClientRect() })" aria-haspopup="menu" aria-label="Archive or delete this strategy" class="inline-grid h-11 w-11 shrink-0 place-items-center rounded-lg text-slate-600 hover:bg-slate-100 sm:h-9 sm:w-9"><svg viewBox="0 0 24 24" fill="currentColor" class="h-4.5 w-4.5" aria-hidden="true"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg></button>
        </div>
        <div class="flex flex-wrap items-end justify-between gap-x-6 gap-y-3">
            <div class="min-w-0">
                @php $title = $draft->version?->strategy?->name ?: ($draft->ir['name'] ?? 'Untitled'); @endphp
                <div x-data="{ edit: false, name: @js($title) }" class="min-w-0">
                    <div x-show="! edit" class="flex items-start gap-2">
                        <h1 class="break-words text-xl font-semibold tracking-tight text-slate-900 sm:text-2xl">{{ $title }}</h1>
                        @unless ($draft->archived_at)
                            <button type="button" x-on:click="edit = true; $nextTick(() => $refs.nm.select())" class="mt-0.5 inline-flex min-h-9 min-w-9 shrink-0 items-center justify-center rounded-lg text-slate-500 hover:bg-slate-100 hover:text-slate-800" aria-label="Rename this strategy" title="Rename">✎</button>
                        @endunless
                    </div>
                    <form x-show="edit" x-cloak x-on:submit.prevent="$wire.rename({{ $draft->id }}, name); edit = false" class="flex flex-wrap items-center gap-2">
                        <label for="rn-{{ $draft->id }}" class="sr-only">Strategy name</label>
                        <input id="rn-{{ $draft->id }}" x-ref="nm" x-model="name" maxlength="80" x-on:keydown.escape="edit = false" class="min-h-10 w-full min-w-0 rounded-xl border border-slate-300 bg-white px-3 text-base font-semibold text-slate-900 sm:w-96">
                        <button type="submit" class="min-h-10 rounded-xl bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700">Save name</button>
                        <button type="button" x-on:click="edit = false" class="min-h-10 rounded-xl px-3 text-sm text-slate-600 hover:bg-slate-100">Cancel</button>
                    </form>
                    @error('rename')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
                <p class="mt-0.5 text-sm text-slate-500">{{ $marketName }}@if ($draft->ir['tf'] ?? null) · {{ strtoupper($draft->ir['tf']) }}@endif @if ($family) · {{ count($family['versions']) }} versions{{ $family['compare'] ? ', compared on the same '.$family['compare']['days'].' '.\Illuminate\Support\Str::plural('day', $family['compare']['days']) : '' }}@else · #{{ $draft->id }}{{ $draft->request_id ? ' · request #'.$draft->request_id : '' }} · {{ $draft->created_at->timezone('Asia/Kolkata')->format('j M') }}@endif @if ($draft->archived_at) · <span class="font-medium text-slate-900">Archived</span>@elseif ($draft->status->value !== 'approved') · <span class="font-medium {{ $open ? 'text-amber-700' : 'text-slate-900' }}">{{ $draft->status->label() }}</span>@endif</p>
            </div>
            @unless ($family)@include('livewire.admin.partials.rule-draft-actions')@endunless
        </div>
    </div>

    @if ($family)
        @include('livewire.admin.partials.strategy-versions')
        @include('livewire.admin.partials.rule-draft-actions')
        <h2 class="pt-3 text-base font-semibold text-slate-900">Version {{ $family['n'] }} in detail</h2>
    @endif

    <div class="space-y-3" wire:key="one-{{ $draft->id }}">
    @if ($draft->status->value !== 'rejected')
        <ol class="grid grid-cols-5 gap-1.5" aria-label="Stage">
            @foreach ($stepNames as $i => $name)
                @php $n = $i + 1; $isDone = $n <= $stage && ! ($n === 1 && $open); $isNow = $open ? $n === 1 : $n === $stage + 1; @endphp
                <li class="border-t-4 pt-1 text-xs {{ $isDone ? 'border-emerald-600 font-medium text-emerald-700' : ($isNow ? 'border-primary-600 font-medium text-primary-700' : 'border-slate-300 text-slate-500') }}" @if ($isNow) aria-current="step" @endif>@if ($numbers && $n >= 3)<button type="button" wire:click="showStage('{{ $key = strtolower($name) }}')" aria-pressed="{{ $shownStage === $key ? 'true' : 'false' }}" title="The numbers of {{ $n === 3 ? 'the backtest' : ($n === 4 ? 'the paper trades' : 'the live trades') }}" class="flex min-h-11 w-full items-center text-left {{ $shownStage === $key ? 'font-bold text-slate-900 underline decoration-2 underline-offset-8' : 'hover:underline hover:underline-offset-8' }}">{{ $name }}</button>@else<span class="flex min-h-11 items-center">{{ $name }}</span>@endif @if ($isDone)<span class="sr-only"> done</span>@endif</li>
            @endforeach
        </ol>
    @endif

    @if ($numbers && $shownStage === 'backtest')
        <x-tg.exam-hidden :hidden="$examHidden ?? null" :after="$examAfter ?? null" />
        <x-tg.real-costs :result="$own?->result ?? []" />
        @php $ownKey = $ownList; $head = ['label' => $family ? 'All days it was tested, after costs' : 'Backtest, after costs', 'net' => $numbers['net'], 'unit' => $numbers['unit'], 'trades' => $numbers['trades'], 'won' => $numbers['won']]; @endphp
    @elseif ($numbers)
        @php
            $live = $shownStage === 'live';
            $ownKey = $setNumbers && $ownList ? $shownStage.'-'.$ownList : null;
            $head = ['label' => $live ? 'Live with real money, after charges' : 'On paper, after costs', 'net' => $setNumbers['net'] ?? null, 'unit' => $setNumbers['symbol'] ?? '₹',
                'trades' => $setNumbers['trades'] ?? 0, 'won' => $setNumbers['win_pct'] ?? null];
        @endphp
    @endif
    @if ($numbers)
        <section class="{{ $card }}" aria-label="{{ ['paper' => 'Paper result', 'live' => 'Live result'][$shownStage] ?? 'Backtest result' }}" wire:loading.class="opacity-60" wire:target="showStage">
            <dl class="grid grid-cols-[minmax(0,1fr)_auto_auto] items-end gap-x-6 px-4 py-3 sm:grid-cols-[auto_auto_auto] sm:justify-start sm:gap-x-12">
                <div><dt class="text-xs text-slate-500">{{ $head['label'] }}</dt><dd class="font-mono text-2xl font-medium tabular-nums {{ $tone($head['net'] ?? 0) }}">{{ RuleDraftList::money($head['net'] === null ? null : (float) $head['net'], $head['unit']) }}</dd></div>
                <div><dt class="text-xs text-slate-500">Trades</dt><dd class="font-mono text-lg tabular-nums text-slate-900">@if ($ownKey)<button type="button" x-data x-on:click="$dispatch('trades-show', { run: '{{ $ownKey }}', only: '' }); $dispatch('open-modal', 'run-trades-{{ $ownKey }}')" class="-my-2 min-h-11 text-primary-600 underline decoration-primary-600/40 underline-offset-4 hover:text-primary-700" aria-label="See all {{ $head['trades'] }} trades">{{ number_format($head['trades']) }}</button>@else{{ number_format($head['trades']) }}@endif</dd></div>
                <div><dt class="text-xs text-slate-500">Win rate</dt><dd class="font-mono text-lg tabular-nums text-slate-900">{{ $head['won'] === null ? '—' : $head['won'].'%' }}</dd></div>
            </dl>
            @if ($shownStage !== 'backtest')
                <div class="space-y-1 border-t border-slate-100 px-4 py-2 text-sm text-slate-700">
                    @if ($set === null)
                        <p>{{ $live ? 'No live trade yet: no real money has been used by this version.' : 'This version has not been on paper yet.' }}</p>
                    @elseif (! $setNumbers)
                        <p>No {{ $live ? 'live' : 'paper' }} trade has closed yet. The numbers fill in from the first one.</p>
                    @endif
                    @if ($o = $set['open'] ?? null)<p>@if ($o['story'] ?? null)<a href="{{ $o['story'] }}" class="text-primary-600 underline decoration-primary-600/40 underline-offset-4 hover:text-primary-700">Open now, day {{ $o['day'] }}</a>@else Open now, day {{ $o['day'] }}@endif @if ($o['net'] !== null) <span class="font-mono font-semibold {{ $tone($o['net']) }}">{{ RuleDraftList::money($o['net'], '₹') }}</span>@endif <span class="text-slate-500">· counted above once it closes</span></p>
                    @elseif ($set['open_count'] ?? 0)<p>{{ $set['open_count'] }} open now <span class="text-slate-500">· counted above once closed</span></p>@endif
                    @if (! $live && $setNumbers && $setNumbers['trades'] < $paperGoal)<p class="text-xs text-slate-500">{{ $setNumbers['trades'] }} of {{ $paperGoal }} trades: too few to judge yet.</p>
                    @elseif ($live && $set === null)<p class="text-xs text-slate-500">Before live: {{ implode(', ', \App\Domain\Strategy\Support\LiveGate::lines()) }}.</p>@endif
                </div>
            @endif
            @if ($ownKey)
                <livewire:admin.strategy-numbers :run="$ownList" :stage="$shownStage" :key="'num'.$ownKey" />
            @elseif ($shownStage === 'backtest')
                <p class="border-t border-slate-100 px-4 py-2 text-xs text-slate-500">{{ $numbers['costs'] === null ? 'Costs are in the result' : RuleDraftList::money($numbers['costs'], $numbers['unit'], false).' of costs are in the result' }}</p>
            @endif
        </section>
    @endif

    @if ($numbers && $shownStage === 'backtest' && ($report = $tradeReport ?? null))
        @include('livewire.admin.partials.trade-report')
    @endif

    @if ($exam)
        @include('livewire.admin.partials.exam-days')
    @endif

    <div class="grid grid-cols-1 items-start gap-3 @4xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <div class="space-y-3">
            @if ($draft->errors)
                <section class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3">
                    <h2 class="text-sm font-semibold text-rose-700">To fix before it can be tested</h2>
                    <ul class="mt-1 list-disc space-y-0.5 pl-5 text-sm text-rose-700">@foreach ($draft->errors as $e)<li class="break-words">{{ $e }}</li>@endforeach</ul>
                </section>
            @endif
            @if ($draft->not_fitting)
                <section class="{{ $card }} px-4 py-3">
                    <h2 class="text-sm font-semibold text-slate-900">Rules our blocks can't say yet</h2>
                    <ul class="mt-1 list-disc space-y-0.5 pl-5 text-sm text-slate-700">@foreach ($draft->not_fitting as $t)<li>{{ $t }}</li>@endforeach</ul>
                </section>
            @endif
            @if ($draft->choices && $open)
                <section class="{{ $card }} px-4 py-3">
                    <h2 class="text-sm font-semibold text-slate-900">Where the video is vague</h2>
                <ul class="mt-2 space-y-3">
                    @foreach ($draft->choices as $ci => $c)
                        @php $now = data_get($draft->ir, preg_replace('/\[(\d+)\]/', '.$1', $c['at'])); @endphp
                        <li class="text-sm text-slate-700" wire:key="ch{{ $ci }}">
                            <p>{{ $c['question'] }}@if ($c['mark'] ?? null) <span class="font-mono text-xs text-slate-500">▶ {{ $c['mark'] }}</span>@endif</p>
                            <div class="mt-1.5 flex flex-wrap gap-2" role="group" aria-label="Options">
                                @foreach ($c['options'] as $oi => $o)
                                    @php $picked = $now === $o; @endphp
                                    <button type="button" @disabled(! $open) wire:click="pick({{ $ci }}, {{ $oi }})" aria-pressed="{{ $picked ? 'true' : 'false' }}"
                                            class="rounded-xl px-3 py-1.5 text-sm font-medium transition disabled:opacity-60 {{ $picked ? 'bg-amber-100 text-amber-900 ring-1 ring-amber-300' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50' }}">{{ is_scalar($o) ? (is_bool($o) ? ($o ? 'yes' : 'no') : $o) : json_encode($o) }}</button>
                                @endforeach
                            </div>
                        </li>
                    @endforeach
                </ul>
                </section>
            @endif

            <details class="{{ $fold }}" aria-labelledby="draft-h" wire:ignore.self @if ($open) open @else x-data x-init="$el.open = $el.parentElement.clientWidth >= 560" @endif>
                <summary class="flex min-h-12 cursor-pointer list-none items-center justify-between gap-3 px-4 py-2 hover:bg-slate-50 [&::-webkit-details-marker]:hidden">
                    <span class="min-w-0"><span id="draft-h" class="block text-sm font-semibold text-slate-900">The rule</span>@if ($starts)<span class="block truncate text-xs text-slate-500 group-open:hidden">{{ $starts['text'] }}</span>@endif</span>
                    {!! $chev !!}
                </summary>
                <div class="border-t border-slate-100">
                @if ($draft->raw)
                    <div class="border-b border-slate-100 px-4 py-2"><button type="button" x-data x-on:click="$dispatch('open-modal', 'draft-raw-{{ $draft->id }}')" title="The AI's reply as it came back" class="min-h-11 text-sm font-medium text-primary-600 hover:text-primary-700 sm:min-h-9">The AI's reply as it came back ›</button></div>
                @endif
                @if ($draft->source_url || ($draft->summary && $draft->summary !== ($draft->ir['name'] ?? null)))
                    <div class="space-y-1 border-b border-slate-100 px-4 py-2.5 text-sm text-slate-700">
                        @if ($draft->summary && $draft->summary !== ($draft->ir['name'] ?? null))<p>{{ $draft->summary }}</p>@endif
                        @if ($draft->source_url)<p><a href="{{ $draft->source_url }}" target="_blank" rel="noopener nofollow" class="font-medium text-primary-600 hover:text-primary-700">▶ Watch the video</a>@if ($draft->ir['source']['creator'] ?? null) <span class="text-slate-500">· {{ $draft->ir['source']['creator'] }}</span>@endif</p>@endif
                    </div>
                @endif
                @if ($lines)
                    <dl class="divide-y divide-slate-100">
                        @foreach ($lines as $l)
                            <div class="grid grid-cols-[4.5rem_minmax(0,1fr)] gap-3 px-4 py-2 text-sm sm:grid-cols-[7rem_minmax(0,1fr)] {{ $l['guess'] ? 'bg-amber-50' : '' }}" wire:key="ln-{{ $l['key'] }}">
                                <dt class="text-slate-500">{{ $l['label'] }}</dt>
                                <dd class="text-slate-900">{{ $l['text'] }}@if ($l['guess'])<span class="ml-2 inline-flex items-center rounded-md bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-800">AI's choice</span>@endif @if ($l['mark'])<span class="whitespace-nowrap font-mono text-xs tabular-nums text-slate-500">▶ {{ $l['mark'] }}</span>@endif</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
                <div class="border-t border-slate-100 px-4 py-2.5 empty:hidden">@if ($draft->status->value === 'approved' && $draft->version)
            <p class="text-xs text-slate-500">Version {{ $draft->version->version_number }}{{ $draft->decided_at ? ', '.$draft->decided_at->timezone('Asia/Kolkata')->format('j M, g:i A').' IST' : '' }}.{{ $draft->note ? ' Note: '.$draft->note : '' }} A change in the builder saves a new draft; this one stays as it is.</p>
        @elseif ($draft->status->value === 'rejected')
            <p class="text-xs text-slate-500">Marked not testable as written{{ $draft->decided_at ? ', '.$draft->decided_at->timezone('Asia/Kolkata')->format('j M, g:i A').' IST' : '' }}.{{ $draft->note ? ' Note: '.$draft->note : '' }}</p>
        @elseif ($draft->note)
            <p class="text-xs text-slate-500">Note: {{ $draft->note }}</p>
        @endif</div>
                </div>
            </details>
    @if ($draft->raw)
        <x-modal name="draft-raw-{{ $draft->id }}" maxWidth="2xl">
            <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
                <h3 class="text-sm font-semibold text-slate-900">The AI's reply as it came back</h3>
                <button type="button" x-on:click="$dispatch('close-modal', 'draft-raw-{{ $draft->id }}')" class="rounded-lg px-2 py-1 text-sm text-slate-500 hover:bg-slate-50" aria-label="Close">✕</button>
            </div>
            <div class="px-5 py-4">
                <p class="text-xs text-slate-500">{{ $draft->model ?: 'AI' }} · draft #{{ $draft->id }}. The blocks above were read from this reply and checked; nothing here is tested until you approve.</p>
                <pre class="mt-3 max-h-[65vh] overflow-auto whitespace-pre-wrap break-words rounded-xl border border-slate-200 bg-slate-50 p-3 font-mono text-xs leading-relaxed text-slate-800">{{ $draft->raw }}</pre>
            </div>
        </x-modal>
    @endif
        </div>

        <div class="space-y-3">
            @if ($open)
                <section class="{{ $card }} px-4 py-3" aria-label="Your decision">
                    <label for="draft-note" class="text-sm font-semibold text-slate-900">Your note <span class="font-normal text-slate-500">(optional)</span></label>
                    <div class="mt-2 flex gap-2">
                        <input id="draft-note" type="text" wire:model="note" placeholder="Why" class="{{ $input }} min-w-0 flex-1">
                        @if ($draft->status->value === 'pending')<button type="button" class="{{ $btn }}" wire:click="decide('needs_person')">Needs a person</button>@endif
                    </div>
                    @if ($draft->status->value === 'pending')<p class="mt-2 text-xs text-slate-500">Approving fixes these rules as a new version before any result is seen.</p>@endif
                </section>
            @endif
            @if ($version)
                @include('livewire.admin.partials.strategy-control-panel')
            @endif
            @if ($draft->transcript)
                <details class="{{ $fold }}">
                    <summary class="{{ $foldHead }}"><span>What the video says</span><span class="flex items-center gap-2 text-xs font-normal text-slate-500">{{ count($draft->transcript) }} {{ \Illuminate\Support\Str::plural('line', count($draft->transcript)) }} {!! $chev !!}</span></summary>
                <ol class="divide-y divide-slate-100 border-t border-slate-100 text-sm">
                    @foreach ($draft->transcript as $t)
                        @php
                            $secs = preg_match('/^(\d{1,3}):([0-5]\d)$/', $t['at'] ?? '', $mm) ? $mm[1] * 60 + $mm[2] : null;
                            $jump = $secs !== null && $draft->source_url ? $draft->source_url.(str_contains($draft->source_url, '?') ? '&' : '?').'t='.$secs.'s' : null;
                        @endphp
                        <li class="flex gap-3 px-4 py-2">
                            <span class="w-12 shrink-0 font-mono text-xs tabular-nums text-slate-500">@if ($jump)<a href="{{ $jump }}" target="_blank" rel="noopener nofollow" class="text-primary-600 hover:text-primary-700">{{ $t['at'] }}</a>@else{{ $t['at'] ?? '' }}@endif</span>
                            <span class="min-w-0 break-words text-slate-800">{{ $t['text'] }}</span>
                        </li>
                    @endforeach
                </ol>
                </details>
            @endif
        </div>
    </div>
</div>
</div>
