{{-- One rule draft on its own screen (mockup 123): what it is, where it stands and the next step on top; the rule, the tests and the history below. --}}
@php
    use App\Domain\PublicLab\Support\RuleDraftList;

    $open = in_array($draft->status->value, ['pending', 'needs_person'], true);
    $stepNames = ['Draft', 'Approved', 'Backtest', 'Paper', 'Live'];
    $runPill = ['queued' => 'bg-slate-100 text-slate-700', 'running' => 'bg-primary-50 text-primary-700', 'done' => 'bg-emerald-50 text-emerald-700', 'failed' => 'bg-rose-50 text-rose-700'];
    $verdictTone = fn ($c) => match ($c) { 'held_up' => 'bg-emerald-50 text-emerald-700', 'did_not_hold_up' => 'bg-rose-50 text-rose-700', default => 'bg-amber-50 text-amber-800' };
    $ist = fn ($t) => $t?->timezone('Asia/Kolkata')->format('j M, g:i A');
    $r1 = fn ($v) => $v === null ? '—' : (($v > 0 ? '+' : ($v < 0 ? '−' : '')).number_format(abs((float) $v), 1));
@endphp
<div>
    <a href="{{ route('system.lab-requests', $filters) }}" wire:navigate class="inline-flex min-h-11 items-center text-sm font-medium text-primary-600 hover:text-primary-700">← All strategies</a>
    <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3">
        <div class="min-w-0">
            <h1 class="break-words text-xl font-semibold tracking-tight text-slate-900 sm:text-2xl">{{ $draft->ir['name'] ?? 'Untitled' }}</h1>
            <p class="mt-1 text-sm text-slate-500">{{ $draft->request_id ? 'Request #'.$draft->request_id.' · ' : '' }}Draft #{{ $draft->id }} · {{ $marketName }}@if ($draft->ir['tf'] ?? null) · {{ strtoupper($draft->ir['tf']) }}@endif · {{ $ist($draft->created_at) }} IST
                <span class="ml-1 inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $draftPill[$draft->status->value] }}">{{ $draft->status->label() }}</span>@if ($draft->archived_at)<span class="ml-1 inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700">Archived</span>@endif</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($draft->archived_at)
                <button type="button" class="{{ $btnMain }}" wire:click="restore({{ $draft->id }})" wire:loading.attr="disabled">Restore</button>
            @else
            @if ($draft->status->value === 'pending')
                <button type="button" class="{{ $btnMain }}" wire:click="decide('approve')" wire:loading.attr="disabled">✓ Approve</button>
            @endif
            @if ($open)
                <button type="button" class="{{ $btn }}" wire:click="decide('reject')" wire:confirm="Mark this draft as not testable as written?">Not testable</button>
            @elseif ($draft->status->value === 'rejected')
                <button type="button" class="{{ $btn }}" wire:click="reopen">↺ Reopen this draft</button>
            @endif
            @if ($canBacktest)
                <button type="button" class="{{ $btnMain }}" wire:click="backtest({{ $draft->id }})" wire:loading.attr="disabled">Run backtest</button>
            @endif
            @if ($canPaper)
                <button type="button" class="{{ $btn }}" wire:click="paper('{{ $canPaper }}', true)" wire:loading.attr="disabled">Start paper</button>
            @endif
            @if ($draft->status->value !== 'rejected')
                <a href="{{ route('system.strategy-builder', ['draft' => $draft->id]) }}" class="{{ $draft->status->value === 'needs_person' ? $btnMain : $btn }}" wire:navigate>Change in the builder</a>
            @endif
            @endif
            <button type="button" x-data x-on:click.stop="$dispatch('retire-menu', { id: {{ $draft->id }}, archived: {{ $draft->archived_at ? 'true' : 'false' }}, at: $el.getBoundingClientRect() })" aria-haspopup="menu" aria-label="Archive or delete this strategy" class="inline-grid h-11 w-11 shrink-0 place-items-center rounded-lg text-slate-600 hover:bg-slate-100 sm:h-9 sm:w-9"><svg viewBox="0 0 24 24" fill="currentColor" class="h-4.5 w-4.5" aria-hidden="true"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg></button>
        </div>
    </div>
</div>

@if ($draft->status->value !== 'rejected')
    <ol class="flex gap-1.5 overflow-x-auto pb-1 text-sm" aria-label="Stage">
        @foreach ($stepNames as $i => $name)
            @php $n = $i + 1; $isDone = $n <= $stage && ! ($n === 1 && $open); $isNow = $open ? $n === 1 : $n === $stage + 1; @endphp
            <li class="shrink-0 whitespace-nowrap rounded-lg border px-3 py-1 font-medium {{ $isDone ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : ($isNow ? 'border-primary-300 bg-primary-50 text-primary-700' : 'border-slate-200 text-slate-500') }}" @if ($isNow) aria-current="step" @endif>{{ $isDone ? '✓ ' : '' }}{{ $name }}</li>
        @endforeach
    </ol>
@endif

@if ($numbers)
    <dl class="{{ $card }} grid grid-cols-2 sm:grid-cols-4">
        @foreach ([['Result after costs', RuleDraftList::money($numbers['net'], $numbers['unit']), $tone($numbers['net'])], ['Trades', number_format($numbers['trades']), ''],
            ['Won', $numbers['won'] === null ? '—' : $numbers['won'].'%', ''], ['Costs', RuleDraftList::money($numbers['costs'], $numbers['unit'], false), '']] as $i => [$label, $value, $colour])
            <div class="border-slate-100 px-4 py-3 {{ $i % 2 ? 'border-l' : '' }} {{ $i > 1 ? 'border-t sm:border-t-0' : '' }} {{ $i === 2 ? 'sm:border-l' : '' }}">
                <dt class="text-xs text-slate-500">{{ $label }}</dt>
                <dd class="mt-0.5 font-mono text-lg font-medium tabular-nums {{ $colour ?: 'text-slate-900' }}">{{ $value }}</dd>
            </div>
        @endforeach
    </dl>
@endif

@if ($open)
    <section class="{{ $card }} px-5 py-4" aria-label="Your decision">
        <label for="draft-note" class="text-sm font-semibold text-slate-900">Your note <span class="font-normal text-slate-500">(optional, kept with your decision)</span></label>
        <div class="mt-2 flex flex-wrap gap-2">
            <input id="draft-note" type="text" wire:model="note" placeholder="Why" class="{{ $input }} min-w-0 flex-1 sm:max-w-md">
            @if ($draft->status->value === 'pending')
                <button type="button" class="{{ $btn }}" wire:click="decide('needs_person')">Needs a person</button>
            @endif
        </div>
        @if ($draft->status->value === 'pending')
            <p class="mt-2 text-xs text-slate-500">Approving fixes these rules as a new version before any result is seen. The rule sheet on the public page is written from these blocks, word for word.</p>
        @endif
    </section>
@endif

<section class="{{ $card }}" aria-labelledby="draft-h">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-5 py-3">
        <h2 id="draft-h" class="text-base font-semibold text-slate-900">The rule</h2>
        @if ($draft->raw)
            <button type="button" x-data x-on:click="$dispatch('open-modal', 'draft-raw-{{ $draft->id }}')" title="The AI's reply as it came back"
                    class="{{ $btn }}" aria-label="Show the AI's reply as it came back">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-4 w-4" aria-hidden="true"><path d="M8 4H6a2 2 0 0 0-2 2v4l-2 2 2 2v4a2 2 0 0 0 2 2h2M16 4h2a2 2 0 0 1 2 2v4l2 2-2 2v4a2 2 0 0 1-2 2h-2"/></svg>
            </button>
        @endif
    </div>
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
    <div class="space-y-4 px-5 py-4">
        @if ($draft->source_url)
            <p class="text-sm text-slate-500">▶ <a href="{{ $draft->source_url }}" target="_blank" rel="noopener nofollow" class="break-all font-medium text-primary-600 hover:text-primary-700">{{ $draft->ir['name'] ?? $draft->source_url }}</a>@if ($draft->ir['source']['creator'] ?? null) · {{ $draft->ir['source']['creator'] }}@endif</p>
        @endif
        @if ($draft->summary)
            <p class="rounded-xl border border-slate-200 bg-slate-50/60 px-4 py-3 text-sm leading-relaxed text-slate-800">{{ $draft->summary }}</p>
        @endif
        @if ($draft->transcript)
            <details class="rounded-xl border border-slate-200" open>
                <summary class="cursor-pointer px-4 py-2.5 text-sm font-semibold text-slate-900">What the video says <span class="font-normal text-slate-500">· {{ count($draft->transcript) }} rules as the AI heard them, with the video time</span></summary>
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

        @if ($lines)
            <dl class="divide-y divide-slate-100 rounded-xl border border-slate-200">
                @foreach ($lines as $l)
                    <div class="grid grid-cols-1 gap-1 px-4 py-2.5 sm:grid-cols-[6rem_minmax(0,1fr)_auto] sm:items-baseline sm:gap-3 {{ $l['guess'] ? 'bg-amber-50' : '' }}" wire:key="ln-{{ $l['key'] }}">
                        <dt class="text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $l['label'] }}</dt>
                        <dd class="text-sm text-slate-900">{{ $l['text'] }}@if ($l['guess'])<span class="ml-2 inline-flex items-center rounded-md bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-800">AI's choice</span>@endif</dd>
                        <dd class="font-mono text-xs tabular-nums text-slate-500">@if ($l['mark'])▶ {{ $l['mark'] }}@endif</dd>
                    </div>
                @endforeach
            </dl>
        @endif

        @if ($draft->errors)
            <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3">
                <p class="text-sm font-semibold text-rose-700">The blocks don't check out yet</p>
                <ul class="mt-1 list-disc space-y-0.5 pl-5 text-sm text-rose-700">@foreach ($draft->errors as $e)<li class="break-words">{{ $e }}</li>@endforeach</ul>
            </div>
        @endif
        @if ($draft->not_fitting)
            <div class="rounded-xl border border-slate-200 px-4 py-3">
                <p class="text-sm font-semibold text-slate-900">Rules our blocks can't say yet</p>
                <ul class="mt-1 list-disc space-y-0.5 pl-5 text-sm text-slate-700">@foreach ($draft->not_fitting as $t)<li>{{ $t }}</li>@endforeach</ul>
            </div>
        @endif

        @if ($draft->choices)
            <div>
                <h3 class="text-sm font-semibold text-slate-900">Where the video is vague</h3>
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
            </div>
        @endif
        @if ($draft->status->value === 'approved' && $draft->version)
            <p class="text-sm text-slate-500">Stored as {{ $draft->version->strategy?->name }} version {{ $draft->version->version_number }}{{ $draft->decided_at ? ', '.$draft->decided_at->timezone('Asia/Kolkata')->format('j M, g:i A').' IST' : '' }}.{{ $draft->note ? ' Note: '.$draft->note : '' }} Changing it in the builder saves a new draft; this version stays as it is.</p>
        @elseif ($draft->status->value === 'rejected')
            <p class="text-sm text-slate-500">Marked not testable as written{{ $draft->decided_at ? ', '.$draft->decided_at->timezone('Asia/Kolkata')->format('j M, g:i A').' IST' : '' }}.{{ $draft->note ? ' Note: '.$draft->note : '' }}</p>
        @elseif ($draft->note)
            <p class="text-sm text-slate-500">Note: {{ $draft->note }}</p>
        @endif
    </div>
</section>

@if ($version)
    <section class="space-y-4" aria-labelledby="tests-h">
        <h2 id="tests-h" class="text-base font-semibold text-slate-900">Tests, paper and history</h2>
        @include('livewire.admin.partials.strategy-control-panel')
    </section>
@endif
